<?php

namespace App\Modules\Core;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// What the app reads after sign-in (Supabase: session.user, profiles row, agency_members, agencies, clients, agency_modules).
final class Me
{
    public static function for(User $user): array
    {
        $profile = DB::table('profiles')->where('id', $user->id)->first(['id', 'email', 'full_name', 'avatar_url']);
        $members = AgencyMember::where('user_id', $user->id)->orderBy('created_at')->get();
        $primary = $members->first(); // the app has no workspace switcher: the oldest membership wins
        $agency = $primary ? Agency::find($primary->agency_id) : null;

        $clients = [];
        if ($primary) {
            $clients = Client::where('agency_id', $primary->agency_id)
                ->when($primary->role === 'client', fn ($q) => $q->where('id', $primary->client_id))
                ->orderByDesc('created_at')->get();
        }

        return [
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'email_confirmed_at' => $user->email_verified_at,
                'last_sign_in_at' => $user->last_sign_in_at,
                'user_metadata' => ['full_name' => $profile?->full_name ?? $user->name, 'needs_password' => (bool) $user->needs_password],
            ],
            'profile' => $profile,
            'membership' => $primary,
            'memberships' => $members,
            'agency' => $agency,
            'clients' => $clients,
            'modules' => $agency ? DB::table('agency_modules')->where('agency_id', $agency->id)->get(['module_id', 'status']) : [],
            'isPlatformAdmin' => $user->isPlatformAdmin(),
        ];
    }
}
