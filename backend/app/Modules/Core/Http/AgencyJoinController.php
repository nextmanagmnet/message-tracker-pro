<?php

namespace App\Modules\Core\Http;

use App\Models\Client;
use App\Modules\Core\Access;
use App\Modules\Core\AgencyLinks;
use App\Modules\Core\Events\AgencyInviteAccepted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

// Edge function agency-join: the ad-account owner's side of an agency invite.
//   POST api/agency-join/preview  (no login)          {token}
//   POST api/agency-join          (login)             {action: accept|leave, clientId, token | linkId}
// Accepting copies the agency's (already encrypted) Business Center token onto the user's tiktok_accounts row,
// so tiktok_accounts must have client_id, advertiser_id, advertiser_name, access_token, managed_by_agency_id.
class AgencyJoinController
{
    public function preview(Request $request)
    {
        $token = $request->json('token');
        // Same answer for unknown, expired, used and revoked tokens.
        if (! AgencyLinks::isTokenShape($token)) {
            return response()->json(['valid' => false]);
        }
        $inv = DB::table('ad_account_invites')->where('token_hash', AgencyLinks::hash($token))
            ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        if (! $inv) {
            return response()->json(['valid' => false]);
        }

        return response()->json([
            'valid' => true,
            'agencyName' => DB::table('agencies')->where('id', $inv->agency_id)->value('name') ?? '',
            'advertiserName' => $inv->advertiser_name ?? '',
        ]);
    }

    public function __invoke(Request $request)
    {
        $body = $request->json()->all();
        $user = $request->user();
        $client = Access::client($user, $body['clientId'] ?? null);
        // Linking or leaving changes the workspace's ad account: owners and admins of the workspace only.
        if (! $user->hasAgencyRole($client->agency_id, 'owner') && ! $user->hasAgencyRole($client->agency_id, 'admin')) {
            return response()->json(['error' => 'Only workspace owners and admins can do this'], 403);
        }

        return match ($body['action'] ?? null) {
            'accept' => $this->accept($client, $user->id, $body['token'] ?? null),
            'leave' => $this->leave($client, (string) ($body['linkId'] ?? '')),
            default => response()->json(['error' => 'Unknown action'], 400),
        };
    }

    private function accept(Client $client, string $userId, mixed $token)
    {
        if (! AgencyLinks::isTokenShape($token)) {
            return $this->error(AgencyLinks::INVITE_INVALID);
        }
        $hash = AgencyLinks::hash($token);
        $inv = DB::table('ad_account_invites')->where('token_hash', $hash)->first();
        $agencyToken = $inv ? DB::table('bc_connections')->where('agency_id', $inv->agency_id)->value('access_token') : null;
        if (! $inv || ! $agencyToken) {
            return $this->error(AgencyLinks::INVITE_INVALID);
        }

        try {
            DB::transaction(function () use ($hash, $client, $userId, $agencyToken) {
                $inv = DB::table('ad_account_invites')->where('token_hash', $hash)->lockForUpdate()->first();
                if (! $inv || $inv->accepted_at || $inv->revoked_at || strtotime($inv->expires_at) < time()) {
                    throw new RuntimeException('invite_invalid');
                }
                if (! DB::table('bc_accounts')->where('agency_id', $inv->agency_id)->where('advertiser_id', $inv->advertiser_id)->exists()) {
                    throw new RuntimeException('account_not_in_agency');
                }
                if ($client->agency_id === $inv->agency_id) {
                    throw new RuntimeException('own_agency');
                }
                $this->saveManagedAccount($client, $inv, $agencyToken);
                try {
                    DB::transaction(fn () => DB::table('agency_client_links')->insert([
                        'id' => (string) Str::uuid(), 'agency_id' => $inv->agency_id,
                        'agency_name' => DB::table('agencies')->where('id', $inv->agency_id)->value('name'),
                        'client_id' => $client->id, 'advertiser_id' => $inv->advertiser_id,
                        'advertiser_name' => $inv->advertiser_name, 'invite_id' => $inv->id,
                    ]));
                } catch (QueryException) { // the one-active-link-per-ad-account index
                    throw new RuntimeException('already_linked');
                }
                DB::table('ad_account_invites')->where('id', $inv->id)->update(['accepted_at' => now(), 'accepted_by' => $userId]);
            });
        } catch (RuntimeException|QueryException $e) {
            return $this->error($this->mapError($e->getMessage()) ?? throw $e);
        }
        event(new AgencyInviteAccepted($client->id, $inv->advertiser_id));

        return response()->json([
            'success' => true,
            'agencyName' => DB::table('agencies')->where('id', $inv->agency_id)->value('name') ?? '',
            'advertiserName' => $inv->advertiser_name ?? '',
        ]);
    }

    private function leave(Client $client, string $linkId)
    {
        $link = Str::isUuid($linkId) ? DB::table('agency_client_links')->where('id', $linkId)->first() : null;
        if (! $link || $link->client_id !== $client->id) {
            return response()->json(['error' => 'Link not found'], 404);
        }

        return AgencyLinksController::endLink($linkId, 'user');
    }

    /** The agency's login becomes the ad account's login; the plan-limit trigger (WOB_LIMIT) may reject the insert. */
    private function saveManagedAccount(Client $client, object $inv, string $agencyToken): void
    {
        $t = DB::table('tiktok_accounts');
        $mine = (clone $t)->where('client_id', $client->id)->where('advertiser_id', $inv->advertiser_id);
        if ($mine->exists()) {
            $mine->update(['access_token' => $agencyToken, 'managed_by_agency_id' => $inv->agency_id]);

            return;
        }
        $row = [
            'id' => (string) Str::uuid(), 'client_id' => $client->id, 'tenant_id' => $client->agency_id, 'agency_id' => $client->agency_id,
            'advertiser_id' => $inv->advertiser_id, 'advertiser_name' => $inv->advertiser_name,
            'access_token' => $agencyToken, 'managed_by_agency_id' => $inv->agency_id, 'created_at' => now(), 'updated_at' => now(),
        ];
        $t->insert(array_intersect_key($row, array_flip(Schema::getColumnListing('tiktok_accounts'))));
    }

    private function mapError(string $m): ?array
    {
        return match (true) {
            str_contains($m, 'WOB_LIMIT') => ['status' => 409, 'error' => 'Your plan allows one TikTok ad account. Disconnect the current one first.', 'code' => 'limit'],
            str_contains($m, 'invite_invalid'), str_contains($m, 'account_not_in_agency') => AgencyLinks::INVITE_INVALID,
            str_contains($m, 'own_agency') => ['status' => 400, 'error' => 'This ad account is managed by your own agency.', 'code' => 'own_agency'],
            str_contains($m, 'already_linked') => ['status' => 409, 'error' => 'This ad account is already linked to another WOB user.', 'code' => 'already_linked'],
            default => null,
        };
    }

    private function error(array $e)
    {
        return response()->json(['error' => $e['error'], 'code' => $e['code']], $e['status']);
    }
}
