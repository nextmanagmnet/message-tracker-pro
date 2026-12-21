<?php

namespace App\Modules\Core;

use App\Models\Agency;
use App\Models\Client;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Str;

// What the Supabase edge-function auth helpers (_shared/auth.ts) and RLS policies did, in one place.
// Every method either returns or throws a JSON error response with the same {error, code?} shape.
final class Access
{
    public static function fail(string $error, int $status, ?string $code = null): never
    {
        throw new HttpResponseException(response()->json(array_filter(['error' => $error, 'code' => $code]), $status));
    }

    /** authorizeAgencyAdmin: the caller is an owner, or an admin holding $permission. */
    public static function agencyPermission(User $user, mixed $agencyId, string $permission = 'clients'): string
    {
        if (! is_string($agencyId) || $agencyId === '') {
            self::fail('agencyId is required', 400);
        }
        if (! Str::isUuid($agencyId) || ! $user->hasAgencyPermission($agencyId, $permission)) {
            self::fail("You don't have permission to do this", 403, 'no_permission');
        }

        return $agencyId;
    }

    public static function owner(User $user, string $agencyId, string $message): void
    {
        if (! $user->hasAgencyRole($agencyId, 'owner')) {
            self::fail($message, 403, 'no_permission');
        }
    }

    /** Staff of the agency (any staff role) or a platform admin. */
    public static function staff(User $user, string $agencyId): void
    {
        if (! $user->inAgency($agencyId) && ! $user->isPlatformAdmin()) {
            self::fail('Access denied', 403);
        }
    }

    /** authorizeClient: the caller may access the client (staff of its agency, or that client's own login). */
    public static function client(User $user, mixed $clientId): Client
    {
        if (! is_string($clientId) || $clientId === '') {
            self::fail('clientId is required', 400);
        }
        $client = Str::isUuid($clientId) ? Client::find($clientId) : null;
        if (! $client || ! $user->canAccessClient($client)) {
            self::fail('Access denied', 403);
        }

        return $client;
    }

    public static function platformAdmin(User $user): void
    {
        if (! $user->isPlatformAdmin()) {
            self::fail('Access denied', 403);
        }
    }

    public static function agency(string $id): Agency
    {
        return (Str::isUuid($id) ? Agency::find($id) : null) ?? self::fail('Not found', 404);
    }
}
