<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// An agency with an owner, an admin (only "clients"), an admin (all, permissions null), a viewer, a client + its login,
// and a second, unrelated agency.
trait CoreWorld
{
    public Agency $agency;

    public Agency $other;

    public Client $client;

    public Client $otherClient;

    public User $owner;

    public User $admin;

    public User $adminAll;

    public User $viewer;

    public User $clientUser;

    public User $otherOwner;

    protected function buildWorld(): void
    {
        config(['wob.app_origins' => 'https://app.test,https://alt.test']);
        $this->agency = Agency::create(['name' => 'Acme']);
        $this->other = Agency::create(['name' => 'Other']);
        $this->client = Client::create(['agency_id' => $this->agency->id, 'name' => 'C1']);
        $this->otherClient = Client::create(['agency_id' => $this->other->id, 'name' => 'C2']);
        $this->owner = $this->member($this->agency, 'owner');
        $this->admin = $this->member($this->agency, 'admin', ['permissions' => ['clients']]);
        $this->adminAll = $this->member($this->agency, 'admin');
        $this->viewer = $this->member($this->agency, 'viewer');
        $this->clientUser = $this->member($this->agency, 'client', ['client_id' => $this->client->id]);
        $this->otherOwner = $this->member($this->other, 'owner');
    }

    protected function member(Agency $agency, string $role, array $extra = []): User
    {
        $u = User::factory()->create();
        DB::table('profiles')->insert(['id' => $u->id, 'email' => $u->email, 'full_name' => $u->name, 'created_at' => now(), 'updated_at' => now()]);
        AgencyMember::create(['agency_id' => $agency->id, 'user_id' => $u->id, 'role' => $role] + $extra);

        return $u;
    }

    protected function as(User $u): static
    {
        Sanctum::actingAs($u);

        return $this;
    }
}
