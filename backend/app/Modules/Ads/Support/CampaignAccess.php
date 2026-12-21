<?php

namespace App\Modules\Ads\Support;

use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

// What the Supabase has_agency_permission / agency_can_run_ads / authorizeCampaigns / authorizeAgencyAdmin enforced.
class CampaignAccess
{
    public static function deny(string $error, int $status = 403, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['error' => $error] + $extra, $status));
    }

    /** Owner always; admin when no permission list is set or it contains $perm. Viewers/client users never. */
    public static function hasPermission(User $user, string $agencyId, string $perm): bool
    {
        $m = AgencyMember::where('user_id', $user->id)->where('agency_id', $agencyId)->first();
        if (! $m) {
            return false;
        }
        if ($m->role === 'owner') {
            return true;
        }
        if ($m->role !== 'admin') {
            return false;
        }
        $p = $m->getAttribute('permissions'); // column added by the team module; null = everything
        if ($p === null) {
            return true;
        }
        $list = is_array($p) ? $p : array_filter(explode(',', trim((string) $p, '{}')));

        return in_array($perm, $list, true);
    }

    /** Agency-level actions (audiences, optimizer apply, Business Center). */
    public static function agencyAdmin(User $user, string $agencyId, string $perm = 'clients'): void
    {
        if (! self::hasPermission($user, $agencyId, $perm)) {
            self::deny("You don't have permission to do this", 403, ['code' => 'no_permission']);
        }
    }

    /** Running ads on a client's ad account. Returns true when it is somebody else's (a linked) account. */
    public static function campaigns(User $user, Client $client): bool
    {
        if (self::hasPermission($user, $client->agency_id, 'campaigns')) {
            return false;
        }
        if (Schema::hasTable('agency_client_links')) {
            $links = DB::table('agency_client_links')->where('client_id', $client->id)->where('status', 'active')->where('can_run_ads', true)->pluck('agency_id');
            foreach ($links as $agencyId) {
                if (self::hasPermission($user, $agencyId, 'campaigns')) {
                    return true;
                }
            }
        }
        self::deny("You can't run ads for this account", 403, ['code' => 'no_permission']);
    }

    /** Any member of the client (client-role users only their own client). */
    public static function member(Client $client): void
    {
        Gate::authorize('access-client', $client);
    }
}
