<?php

namespace App\Modules\Studio;

use App\Models\User;

// Replaces RLS + user_in_agency / has_agency_permission / is_platform_admin, on top of the core User helpers.
// Client-role logins are never agency staff.
class Access
{
    public static function requireMember(User $u, mixed $agency): string
    {
        if (! is_string($agency) || ! preg_match('/^[0-9a-f-]{36}$/i', $agency)) {
            throw new StudioException('bad_request', 'agencyId is required');
        }
        if (! $u->inAgency($agency) && ! $u->isPlatformAdmin()) {
            throw new StudioException('forbidden');
        }

        return $agency;
    }

    /** The 'clients' permission (or $perm): what the edge functions required via authorizeAgencyAdmin. */
    public static function requireManage(User $u, mixed $agency, string $perm = 'clients'): string
    {
        if (! is_string($agency) || ! preg_match('/^[0-9a-f-]{36}$/i', $agency)) {
            throw new StudioException('bad_request', 'agencyId is required');
        }
        if (! $u->hasAgencyPermission($agency, $perm)) {
            throw new StudioException('forbidden');
        }

        return $agency;
    }

    public static function requirePlatformAdmin(User $u): void
    {
        if (! $u->isPlatformAdmin()) {
            throw new StudioException('forbidden');
        }
    }
}
