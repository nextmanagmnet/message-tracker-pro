<?php

namespace App\Modules\Core\Http;

use App\Modules\Core\Access;
use App\Modules\Core\AgencyLinks;
use App\Modules\Money\Models\BcConnection;
use App\Modules\Money\Services\TikTok;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Edge function agency-links. Body: {action, agencyId, ...}; owners, or admins with "ad_accounts".
// Invite tokens are returned once; only their hash is stored.
class AgencyLinksController
{
    public function __invoke(Request $request)
    {
        $body = $request->json()->all();
        $agencyId = Access::agencyPermission($request->user(), $body['agencyId'] ?? null, 'ad_accounts');

        return match ($body['action'] ?? null) {
            'list' => $this->list($agencyId),
            'invite' => $this->invite($request, $agencyId, $body),
            'revoke-invite' => $this->revokeInvite($agencyId, $body),
            'unlink' => $this->unlink($agencyId, $body),
            'refresh' => $this->refresh($agencyId),
            default => response()->json(['error' => 'Unknown action'], 400),
        };
    }

    /** Read the ad accounts under the agency's Business Centers (Money's TikTok service) and remember them. */
    private function refresh(string $agencyId)
    {
        $conn = BcConnection::where('agency_id', $agencyId)->first();
        if (! $conn) {
            return response()->json(['error' => 'Connect your TikTok Business Center first', 'code' => 'not_connected'], 400);
        }
        if ($conn->selected_bc_ids === []) {
            return response()->json(['error' => 'Choose which Business Centers to use first', 'code' => 'choose_bc'], 409);
        }
        $all = TikTok::loadAllBcs($conn->access_token, $conn->selected_bc_ids);
        if (! empty($all['error'])) {
            return response()->json(['error' => $all['error'], 'code' => 'tiktok_error'], 502);
        }

        return response()->json(['accounts' => TikTok::saveBcAccounts($agencyId, $all['bcs'])]);
    }

    /** A Business Center disconnect ends every active link first, so the users' copies of its login go with it. */
    public static function endAll(string $agencyId): void
    {
        foreach (DB::table('agency_client_links')->where('agency_id', $agencyId)->where('status', 'active')->pluck('id') as $id) {
            self::endLink($id, 'agency');
        }
    }

    private function list(string $agencyId)
    {
        $accts = DB::table('bc_accounts')->where('agency_id', $agencyId)->orderBy('advertiser_name')->limit(5000)
            ->get(['advertiser_id', 'advertiser_name', 'bc_id', 'bc_name']);
        $invs = DB::table('ad_account_invites')->where('agency_id', $agencyId)->whereNull('accepted_at')->whereNull('revoked_at')
            ->get(['id', 'advertiser_id', 'created_at', 'expires_at']);
        $links = DB::table('agency_client_links')->where('agency_id', $agencyId)->orderByDesc('linked_at')
            ->get(['id', 'advertiser_id', 'status', 'linked_at']);

        return response()->json([
            'needsRefresh' => $accts->isEmpty() && DB::table('bc_connections')->where('agency_id', $agencyId)->exists(),
        ] + AgencyLinks::buildList($accts, $invs, $links));
    }

    private function invite(Request $request, string $agencyId, array $body)
    {
        $ids = $body['advertiserIds'] ?? null;
        if (! is_array($ids) || count($ids) < 1 || count($ids) > 50 || array_filter($ids, fn ($i) => ! is_string($i) || $i === '')) {
            return response()->json(['error' => 'Pick between 1 and 50 ad accounts'], 400);
        }
        $ids = array_values(array_unique($ids));
        $note = is_string($body['note'] ?? null) && trim($body['note']) !== '' ? mb_substr(trim($body['note']), 0, 200) : null;

        $known = DB::table('bc_accounts')->where('agency_id', $agencyId)->whereIn('advertiser_id', $ids)->pluck('advertiser_name', 'advertiser_id');
        if (count(array_diff($ids, $known->keys()->all()))) {
            return response()->json(['error' => 'Some of those ad accounts are not in your Business Centers. Refresh the list.'], 400);
        }
        if (DB::table('agency_client_links')->where('agency_id', $agencyId)->where('status', 'active')->whereIn('advertiser_id', $ids)->exists()) {
            return response()->json(['error' => 'Some of those ad accounts have already joined'], 400);
        }
        if (! AgencyLinks::joinUrl('x')) {
            return response()->json(['error' => 'APP_ORIGINS is not configured'], 500);
        }

        $links = DB::transaction(function () use ($ids, $agencyId, $known, $note, $request) {
            $out = [];
            foreach ($ids as $advertiserId) {
                $token = AgencyLinks::newToken();
                // One open invite per account: retire the old one first.
                DB::table('ad_account_invites')->where('agency_id', $agencyId)->where('advertiser_id', $advertiserId)
                    ->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
                DB::table('ad_account_invites')->insert([
                    'id' => (string) Str::uuid(), 'agency_id' => $agencyId, 'advertiser_id' => $advertiserId,
                    'advertiser_name' => $known[$advertiserId], 'token_hash' => AgencyLinks::hash($token),
                    'note' => $note, 'created_by' => $request->user()->id,
                ]);
                $out[] = ['advertiserId' => $advertiserId, 'name' => $known[$advertiserId] ?? $advertiserId, 'url' => AgencyLinks::joinUrl($token)];
            }

            return $out;
        });

        return response()->json(['links' => $links]);
    }

    private function revokeInvite(string $agencyId, array $body)
    {
        $id = (string) ($body['inviteId'] ?? '');
        $n = Str::isUuid($id) ? DB::table('ad_account_invites')->where('id', $id)->where('agency_id', $agencyId)
            ->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]) : 0;

        return $n ? response()->json(['success' => true]) : response()->json(['error' => 'That invite is no longer open'], 404);
    }

    private function unlink(string $agencyId, array $body)
    {
        $id = (string) ($body['linkId'] ?? '');
        $link = Str::isUuid($id) ? DB::table('agency_client_links')->where('id', $id)->where('agency_id', $agencyId)->first() : null;
        if (! $link) {
            return response()->json(['error' => 'Link not found'], 404);
        }

        return self::endLink($id, 'agency');
    }

    /** end_agency_link: revoke the link and delete the agency's login copy on the user's ad account, atomically. */
    public static function endLink(string $linkId, string $by)
    {
        return DB::transaction(function () use ($linkId, $by) {
            $l = DB::table('agency_client_links')->where('id', $linkId)->lockForUpdate()->first();
            if (! $l || $l->status !== 'active') {
                return response()->json(['error' => 'This link has already ended'], 409);
            }
            DB::table('agency_client_links')->where('id', $linkId)->update(['status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $by]);
            if (Schema::hasColumn('tiktok_accounts', 'managed_by_agency_id')) {
                DB::table('tiktok_accounts')->where('client_id', $l->client_id)->where('advertiser_id', $l->advertiser_id)
                    ->where('managed_by_agency_id', $l->agency_id)->delete();
            }

            return response()->json(['success' => true]);
        });
    }
}
