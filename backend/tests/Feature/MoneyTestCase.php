<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use App\Modules\Money\Support\Tokens;
use App\Modules\Wallet\Ledger;
use App\Modules\Wallet\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Agency A: owner, admin (all permissions), limited admin (no funding), viewer, and the login of client C1.
// Agency B: its own owner and client C2. Nothing here talks to the network.
abstract class MoneyTestCase extends TestCase
{
    use RefreshDatabase;

    protected Agency $agency;

    protected Agency $other;

    protected Client $client;

    protected Client $client2;

    protected User $owner;

    protected User $admin;

    protected User $limited;

    protected User $viewer;

    protected User $clientUser;

    protected User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agency = Agency::create(['name' => 'A']);
        $this->other = Agency::create(['name' => 'B']);
        $this->client = Client::create(['agency_id' => $this->agency->id, 'name' => 'Client One']);
        $this->client2 = Client::create(['agency_id' => $this->other->id, 'name' => 'Client Two']);
        $this->owner = $this->member($this->agency, 'owner');
        $this->admin = $this->member($this->agency, 'admin');
        $this->limited = $this->member($this->agency, 'admin', ['campaigns']);
        $this->viewer = $this->member($this->agency, 'viewer');
        $this->clientUser = $this->member($this->agency, 'client', null, $this->client);
        $this->outsider = $this->member($this->other, 'owner');
    }

    protected function member(Agency $agency, string $role, ?array $permissions = null, ?Client $client = null): User
    {
        $u = User::factory()->create();
        $m = AgencyMember::create(['agency_id' => $agency->id, 'user_id' => $u->id, 'role' => $role, 'client_id' => $client?->id]);
        if ($permissions !== null) {
            DB::table('agency_members')->where('id', $m->id)->update(['permissions' => json_encode($permissions)]);
        }

        return $u;
    }

    protected function as(User $u): static
    {
        Sanctum::actingAs($u);

        return $this;
    }

    protected function walletCode(?Client $c = null): string
    {
        return Wallet::for(($c ?? $this->client)->id)->reference_code;
    }

    protected function fundWallet(string $amount, ?Client $c = null): void
    {
        Ledger::apply(($c ?? $this->client)->id, $amount, 'topup', 'seed', (string) Str::uuid());
    }

    protected function balance(?Client $c = null): string
    {
        return (string) Wallet::for(($c ?? $this->client)->id)->balance;
    }

    protected function entries(?Client $c = null): int
    {
        return DB::table('wallet_entries')->where('client_id', ($c ?? $this->client)->id)->count();
    }

    protected function adAccount(string $advertiserId = '7001', ?Client $c = null, string $token = 'tok-account'): void
    {
        $c ??= $this->client;
        DB::table('tiktok_accounts')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $c->agency_id, 'client_id' => $c->id, 'advertiser_id' => $advertiserId,
            'advertiser_name' => "Account {$advertiserId}", 'access_token' => Tokens::seal($token),
        ]);
    }

    protected function bcAccount(string $advertiserId = '7001', ?Agency $a = null, string $bcId = '1110001'): void
    {
        DB::table('bc_accounts')->insert(['agency_id' => ($a ?? $this->agency)->id, 'bc_id' => $bcId, 'bc_name' => 'BC', 'advertiser_id' => $advertiserId, 'advertiser_name' => "Account {$advertiserId}"]);
    }
}
