<?php

namespace App\Modules\Core;

use App\Models\AgencyMember;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

// Shared by team-invite and client-invite. The Supabase "one-time sign-in link" becomes a one-time password-set
// link: we create the login (needs_password, unverified, random password) and hand back
// {origin}/accept-invite?token=..&email=.. ; POST api/auth/accept-invite finishes it (see AuthController).
final class Invites
{
    /** The caller's origin when it is in APP_ORIGINS, else the first one. */
    public static function origin(Request $request): string
    {
        $allowed = self::origins();
        $asked = rtrim((string) $request->header('Origin'), '/');

        return in_array($asked, $allowed, true) ? $asked : ($allowed[0] ?? '');
    }

    /** @return list<string> */
    public static function origins(): array
    {
        return array_values(array_filter(array_map(fn ($o) => rtrim(trim($o), '/'), explode(',', (string) config('wob.app_origins')))));
    }

    public static function emailTaken(string $email): bool
    {
        return User::whereRaw('lower(email) = ?', [$email])->exists();
    }

    /** Creates the half-made login and returns the one-time link. */
    public static function createLogin(string $email, Request $request): string
    {
        $user = new User(['name' => '', 'email' => $email, 'password' => Hash::make(Str::random(40))]);
        $user->forceFill(['needs_password' => true])->save();
        DB::table('profiles')->insert(['id' => $user->id, 'email' => $email, 'full_name' => '', 'created_at' => now(), 'updated_at' => now()]);

        return self::origin($request).'/accept-invite?token='.Password::broker('invites')->createToken($user).'&email='.urlencode($email);
    }

    /** Drop the half-created login of a revoked invite, but only one this invite made that never signed in. */
    public static function dropUnusedLogin(string $email): void
    {
        $u = User::whereRaw('lower(email) = ?', [$email])->first();
        if ($u && $u->last_sign_in_at === null && $u->needs_password) {
            $u->delete();
        }
    }

    /**
     * accept_client_invite / accept_team_invite: turn a verified-email user's pending invite into membership.
     * Returns 'client', 'team' or null. Client invites first, like the app did.
     */
    public static function acceptPending(User $user): ?string
    {
        if (! $user->email_verified_at) {
            return null;
        }
        $email = strtolower($user->email);

        return DB::transaction(function () use ($user, $email) {
            $c = DB::table('client_invites')->whereRaw('lower(email) = ?', [$email])->whereNull('accepted_at')->lockForUpdate()->first();
            if ($c) {
                AgencyMember::firstOrCreate(
                    ['user_id' => $user->id, 'agency_id' => $c->agency_id],
                    ['role' => 'client', 'client_id' => $c->client_id],
                );
                DB::table('client_invites')->where('id', $c->id)->update(['accepted_at' => now(), 'accepted_by' => $user->id]);

                return 'client';
            }
            $t = DB::table('team_invites')->whereRaw('lower(email) = ?', [$email])->whereNull('accepted_at')->lockForUpdate()->first();
            if ($t) {
                AgencyMember::firstOrCreate(
                    ['user_id' => $user->id, 'agency_id' => $t->agency_id],
                    ['role' => $t->role, 'permissions' => $t->role === 'admin' ? json_decode($t->permissions, true) : []],
                );
                DB::table('team_invites')->where('id', $t->id)->update(['accepted_at' => now(), 'accepted_by' => $user->id]);

                return 'team';
            }

            return null;
        });
    }
}
