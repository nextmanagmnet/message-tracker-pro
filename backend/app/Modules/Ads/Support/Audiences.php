<?php

namespace App\Modules\Ads\Support;

use App\Modules\Ads\Models\TiktokAccount;
use App\Modules\Ads\Models\TiktokAudience;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

// TikTok Customer File audiences from a client's real buyers / qualified leads, plus optional lookalikes.
class Audiences
{
    public const SOURCE_STAGES = ['buyers' => ['client'], 'qualified' => ['qualified', 'client']];

    public const LOOKALIKE_SIZES = ['NARROW', 'BALANCED', 'BROAD'];

    // TikTok will not deliver to, or build a lookalike from, a seed under 1,000 matched people.
    public const MIN_SIZE = 1000;

    public const RECONNECT = 'RECONNECT_TIKTOK'; // the page shows its "reconnect TikTok" state for this message

    private const RECONNECT_CODES = [40001, 40100, 40101, 40102, 40104, 40105];

    /** "9665xxxxxxxx[:device]@s.whatsapp.net" -> "+9665xxxxxxxx" (E.164). Anything not 8-15 digits is not a phone. */
    public static function e164(?string $jid): ?string
    {
        $digits = preg_replace('/\D/', '', explode(':', explode('@', (string) $jid)[0])[0]);
        $n = strlen($digits);

        return $n >= 8 && $n <= 15 ? "+{$digits}" : null;
    }

    /** One SHA-256 per line, de-duplicated and sorted so the same members always give the same file. */
    public static function membersFile(array $jids): array
    {
        $phones = array_unique(array_filter(array_map([self::class, 'e164'], $jids)));
        $hashes = array_map(fn ($p) => hash('sha256', $p), $phones);
        sort($hashes);

        return ['csv' => implode("\n", $hashes), 'count' => count($hashes)];
    }

    public static function needsReconnect(int $code, string $message): bool
    {
        return in_array($code, self::RECONNECT_CODES, true) || (bool) preg_match('/permission|scope|access token|unauthori/i', $message);
    }

    public static function account(string $clientId): ?TiktokAccount
    {
        return TiktokAccount::where('client_id', $clientId)->first();
    }

    // WhatsApp numbers of the client's leads at the source's stages.
    private static function members(string $clientId, string $source): array
    {
        if (! Schema::hasTable('conversation_contacts')) {
            return self::membersFile([]);
        }
        $jids = DB::table('conversations')->join('leads', 'leads.id', '=', 'conversations.lead_id')
            ->join('conversation_contacts', 'conversation_contacts.conversation_id', '=', 'conversations.id')
            ->where('conversations.client_id', $clientId)->whereIn('leads.stage', self::SOURCE_STAGES[$source])->pluck('contact_jid')->all();

        return self::membersFile($jids);
    }

    /** Uploads the current members and either creates the TikTok audience or replaces its contents. Throws on failure. */
    public static function sync(TiktokAccount $account, TiktokAudience $row): TiktokAudience
    {
        $row->update(['status' => 'syncing', 'error' => null]);
        try {
            ['csv' => $csv, 'count' => $count] = self::members($row->client_id, $row->source);
            if ($count === 0) {
                throw new RuntimeException('No members with a WhatsApp number yet');
            }
            $d = TikTok::upload('dmp/custom_audience/file/upload/', $account->access_token, [
                'advertiser_id' => $account->advertiser_id, 'calculate_type' => 'PHONE_SHA256', 'file_signature' => md5($csv),
            ], 'file', $csv, 'members.csv');
            $filePath = $d['file_path'] ?? null;
            if (! $filePath) {
                throw new RuntimeException('Upload failed');
            }
            $audienceId = $row->tiktok_audience_id;
            if ($audienceId) {
                TikTok::call('dmp/custom_audience/update/', $account->access_token, [], [
                    'advertiser_id' => $account->advertiser_id, 'custom_audience_id' => $audienceId, 'action' => 'REPLACE', 'file_paths' => [$filePath],
                ]);
            } else {
                $c = TikTok::call('dmp/custom_audience/create/', $account->access_token, [], [
                    'advertiser_id' => $account->advertiser_id, 'custom_audience_name' => $row->name, 'file_paths' => [$filePath], 'calculate_type' => 'PHONE_SHA256',
                ]);
                $audienceId = ! empty($c['custom_audience_id']) ? (string) $c['custom_audience_id'] : null;
                if (! $audienceId) {
                    throw new RuntimeException('TikTok did not return an audience id');
                }
            }
            $row->update(['tiktok_audience_id' => $audienceId, 'member_count' => $count, 'status' => 'ready', 'error' => null, 'last_synced_at' => now()]);

            return $row;
        } catch (Throwable $e) {
            $row->update(['status' => 'failed', 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /** Scheduler: re-uploads every ready (or failed: last week's hiccup must not stop the refresh) audience. */
    public static function refreshAll(): array
    {
        $refreshed = 0;
        $failures = [];
        foreach (TiktokAudience::whereIn('status', ['ready', 'failed'])->whereNotNull('tiktok_audience_id')->get() as $row) {
            $account = self::account($row->client_id);
            if (! $account) {
                continue;
            }
            try {
                self::sync($account, $row);
                $refreshed++;
            } catch (Throwable $e) {
                $failures[$row->id] = $e->getMessage();
            }
        }
        Jobs::log('tiktok-audiences', $failures ? 'partial' : 'success', null, ['refreshed' => $refreshed, 'failures' => $failures]);

        return compact('refreshed', 'failures');
    }
}
