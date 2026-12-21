<?php

namespace App\Modules\Money\Support;

use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

// The permission rules Supabase enforced with RLS and the has_agency_* functions, in one place.
class Access
{
    /** Staff of the client's agency, or the client's own login. Returns the Client or a 4xx response. */
    public static function client(Request $r, mixed $clientId): Client|JsonResponse
    {
        if (! is_string($clientId) || $clientId === '') {
            return response()->json(['error' => 'clientId is required'], 400);
        }
        $client = Str::isUuid($clientId) ? Client::find($clientId) : null;

        return $client && $r->user()->canAccessClient($client)
            ? $client
            : response()->json(['error' => 'Access denied'], 403);
    }

    /** Owner, or an admin holding $perm (agency_members.permissions: null = all). Returns the agency id or a 4xx. */
    public static function agency(Request $r, mixed $agencyId, string $perm = 'funding'): string|JsonResponse
    {
        if (! is_string($agencyId) || $agencyId === '') {
            return response()->json(['error' => 'agencyId is required'], 400);
        }

        return Str::isUuid($agencyId) && self::can($r->user(), $agencyId, $perm)
            ? $agencyId
            : response()->json(['error' => "You don't have permission to do this", 'code' => 'no_permission'], 403);
    }

    public static function can(User $u, string $agencyId, string $perm): bool
    {
        $m = AgencyMember::where('user_id', $u->id)->where('agency_id', $agencyId)->first();
        if (! $m) {
            return false;
        }
        if ($m->role === 'owner') {
            return true;
        }
        if ($m->role !== 'admin') {
            return false;
        }
        $p = $m->getAttribute('permissions'); // column may arrive with the team module; absent/null = unrestricted
        if (is_string($p)) {
            $p = json_decode($p, true) ?? explode(',', trim($p, '{}'));
        }

        return $p === null || in_array($perm, $p, true);
    }

    /** Exact role, like has_agency_role. */
    public static function hasRole(User $u, string $agencyId, string $role): bool
    {
        return AgencyMember::where('user_id', $u->id)->where('agency_id', $agencyId)->where('role', $role)->exists();
    }

    public static function ownerOrAdmin(Request $r, mixed $agencyId): string|JsonResponse
    {
        if (is_string($agencyId) && Str::isUuid($agencyId)
            && (self::hasRole($r->user(), $agencyId, 'owner') || self::hasRole($r->user(), $agencyId, 'admin'))) {
            return $agencyId;
        }

        return response()->json(['error' => "You don't have permission to do this", 'code' => 'no_permission'], 403);
    }
}
