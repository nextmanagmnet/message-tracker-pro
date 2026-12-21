<?php

namespace App\Modules\Studio;

use Illuminate\Support\Carbon;

// What the publish cron does with a post (port of publish.ts chooseMethod + weekGen publishDecision/pickAccount).
// Until the Studio Meta/TikTok apps are approved every post goes the download way: only a note is recorded.
class Publishing
{
    public const READY_NOTE = 'ready_to_post';

    /** @return array{method: string, reason: string} */
    public static function chooseMethod(?string $accountStatus, bool $appApproved, bool $hasAccount = true): array
    {
        if (! $hasAccount) {
            return ['method' => 'download', 'reason' => 'no_account'];
        }

        return match (true) {
            $accountStatus === 'revoked' => ['method' => 'blocked', 'reason' => 'revoked'],
            $accountStatus === 'needs_reconnect' => ['method' => 'blocked', 'reason' => 'needs_reconnect'],
            $accountStatus === 'pending_approval' || ! $appApproved => ['method' => 'download', 'reason' => 'app_not_approved'],
            default => ['method' => 'api', 'reason' => 'ok'],
        };
    }

    /** @return array{action: string, note?: string} skip | note | api */
    public static function decide(object $post, ?object $account, bool $appApproved, array $notes, Carbon $now): array
    {
        $due = $post->scheduled_for !== null && Carbon::parse($post->scheduled_for)->lte($now);
        if (! in_array($post->status, ['approved', 'scheduled'], true) || ! $due || $post->external_post_id) {
            return ['action' => 'skip'];
        }
        $m = self::chooseMethod($account?->status, $appApproved, $account !== null);
        if ($m['method'] === 'api') {
            return ['action' => 'api'];
        }
        $note = $m['method'] === 'download' ? self::READY_NOTE : 'blocked: '.$m['reason'];

        return in_array($note, $notes, true) ? ['action' => 'skip'] : ['action' => 'note', 'note' => $note];
    }

    /** A connected account for the post's platform first, else any for that platform. */
    public static function pickAccount(iterable $accounts, string $agency, ?string $platform): ?object
    {
        if (! $platform) {
            return null;
        }
        $mine = collect($accounts)->filter(fn ($a) => $a->agency_id === $agency && $a->platform === $platform);

        return $mine->firstWhere('status', 'connected') ?? $mine->first();
    }
}
