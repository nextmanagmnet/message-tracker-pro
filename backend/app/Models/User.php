<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids, Notifiable;

    /** Staff of the client's agency, or the client's own user (same rule as Supabase user_can_access_client). */
    public function canAccessClient(Client $client): bool
    {
        return AgencyMember::where('user_id', $this->id)
            ->where('agency_id', $client->agency_id)
            ->where(fn ($q) => $q->where('role', '<>', 'client')->orWhere('client_id', $client->id))
            ->exists();
    }

    /** has_agency_role: the user's membership in this agency has exactly this role. */
    public function hasAgencyRole(string $agencyId, string $role): bool
    {
        return AgencyMember::where(['user_id' => $this->id, 'agency_id' => $agencyId, 'role' => $role])->exists();
    }

    /** has_agency_permission: owners always; admins when permissions is null (all) or lists it. Never viewers/clients. */
    public function hasAgencyPermission(string $agencyId, string $permission): bool
    {
        $m = AgencyMember::where(['user_id' => $this->id, 'agency_id' => $agencyId])->first();

        return $m && ($m->role === 'owner'
            || ($m->role === 'admin' && ($m->permissions === null || in_array($permission, $m->permissions, true))));
    }

    /** user_in_agency: staff of the agency; client logins are deliberately not staff. */
    public function inAgency(string $agencyId): bool
    {
        return AgencyMember::where('user_id', $this->id)->where('agency_id', $agencyId)->where('role', '<>', 'client')->exists();
    }

    public function isPlatformAdmin(): bool
    {
        return \Illuminate\Support\Facades\DB::table('platform_admins')->where('user_id', $this->id)->exists();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
