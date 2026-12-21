<?php

namespace App\Http\Controllers;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use App\Modules\Core\Invites;
use App\Modules\Core\Me;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;

// Token auth for the React app (Sanctum). Imported Supabase users keep their bcrypt passwords: GoTrue stores
// bcrypt ($2a$/$2b$), which PHP's password_verify accepts, and a hash made with other rounds is upgraded on login.
class AuthController
{
    private function session(User $user, int $status = 200)
    {
        return response()->json(['token' => $user->createToken('app')->plainTextToken] + Me::for($user), $status);
    }

    /** password_verify reads GoTrue's $2a$ bcrypt; Laravel's Hash::check refuses anything but $2y$. */
    private static function passwordMatches(string $plain, string $hash): bool
    {
        return password_verify($plain, $hash);
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $user = User::whereRaw('lower(email) = ?', [strtolower($data['email'])])->first();
        $ok = $user && self::passwordMatches($data['password'], $user->getRawOriginal('password'));
        if (! $ok) {
            return response()->json(['error' => 'Wrong email or password'], 422);
        }
        if (! $user->email_verified_at) {
            return response()->json(['error' => 'Email not confirmed'], 403);
        }
        $user->forceFill(['last_sign_in_at' => now()]);
        if (Hash::needsRehash($user->getRawOriginal('password'))) {
            $user->forceFill(['password' => $data['password']]); // 'hashed' cast re-hashes with our rounds
        }
        $user->save();

        return $this->session($user);
    }

    /** handle_new_user: every signup gets its own agency (and, for individuals, their one client). */
    public function register(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email|max:255',
            'password' => ['required', 'string', PasswordRule::min(8)],
            'full_name' => 'nullable|string|max:200',
            'company_name' => 'nullable|string|max:200',
            'account_type' => 'nullable|in:individual,agency',
        ]);
        $email = strtolower($data['email']);
        if (Invites::emailTaken($email)) {
            return response()->json(['error' => 'That email already has an account'], 409);
        }
        $name = trim($data['full_name'] ?? '');
        $company = trim($data['company_name'] ?? '');
        $type = ($data['account_type'] ?? null) === 'individual' ? 'individual' : 'agency';

        // No mail delivery is needed to sign up, so the address counts as confirmed (see Core README).
        $user = DB::transaction(function () use ($email, $data, $name, $company, $type) {
            $user = new User(['name' => $name, 'email' => $email, 'password' => $data['password']]);
            $user->forceFill(['email_verified_at' => now()])->save();
            DB::table('profiles')->insert(['id' => $user->id, 'email' => $email, 'full_name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            $agency = Agency::create(['name' => $company ?: ($name ?: 'My Agency'), 'account_type' => $type]);
            AgencyMember::create(['agency_id' => $agency->id, 'user_id' => $user->id, 'role' => 'owner']);
            if ($type === 'individual') {
                Client::create(['agency_id' => $agency->id, 'name' => $company ?: ($name ?: 'My Business')]);
            }

            return $user;
        });

        return $this->session($user, 201);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    public function me(Request $request)
    {
        return response()->json(Me::for($request->user()));
    }

    /** accept_client_invite / accept_team_invite, for a signed-in user whose invite is still pending. */
    public function acceptInvites(Request $request)
    {
        return response()->json(['accepted' => Invites::acceptPending($request->user())] + Me::for($request->user()));
    }

    public function forgotPassword(Request $request)
    {
        $data = $request->validate(['email' => 'required|email']);
        Password::sendResetLink(['email' => strtolower($data['email'])]);

        return response()->json(['success' => true]); // same answer whether or not the address exists
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'token' => 'required|string', 'password' => ['required', 'string', PasswordRule::min(8)]]);
        $status = Password::reset(
            ['email' => strtolower($data['email']), 'token' => $data['token'], 'password' => $data['password']],
            function (User $user, string $password) {
                // A reset link proves the mailbox, so it also confirms the address.
                $user->forceFill(['password' => $password, 'needs_password' => false, 'email_verified_at' => $user->email_verified_at ?? now()])->save();
                $user->tokens()->delete();
            },
        );

        return $status === Password::PasswordReset
            ? response()->json(['success' => true])
            : response()->json(['error' => 'This reset link is invalid or has expired'], 422);
    }

    /** The invited person sets their password from the one-time link; that also confirms the email and joins the agency. */
    public function acceptInvite(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'token' => 'required|string', 'password' => ['required', 'string', PasswordRule::min(8)]]);
        $user = User::whereRaw('lower(email) = ?', [strtolower($data['email'])])->first();
        if (! $user || ! $user->needs_password || ! Password::broker('invites')->tokenExists($user, $data['token'])) {
            return response()->json(['error' => 'This invite link is invalid or has expired'], 422);
        }
        DB::transaction(function () use ($user, $data) {
            $user->forceFill(['password' => $data['password'], 'needs_password' => false, 'email_verified_at' => $user->email_verified_at ?? now(), 'last_sign_in_at' => now()])->save();
            Password::broker('invites')->deleteToken($user);
            Invites::acceptPending($user);
        });

        return $this->session($user);
    }

    /** updateUser({password}). Needs the current password, except for an invited user who has none yet. */
    public function changePassword(Request $request)
    {
        $data = $request->validate(['password' => ['required', 'string', PasswordRule::min(8)], 'current_password' => 'nullable|string']);
        $user = $request->user();
        if (! $user->needs_password && ! self::passwordMatches($data['current_password'] ?? '', $user->getRawOriginal('password'))) {
            return response()->json(['error' => 'Your current password is not right'], 422);
        }
        $user->forceFill(['password' => $data['password'], 'needs_password' => false])->save();
        $keep = $user->currentAccessToken()->id ?? null; // a transient token has none
        $user->tokens()->when($keep, fn ($q) => $q->where('id', '<>', $keep))->delete();

        return response()->json(['success' => true]);
    }
}
