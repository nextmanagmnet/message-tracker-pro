<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use App\Modules\Wallet\Ledger;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletEntry;
use App\Modules\Wallet\Models\WhishPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class WalletWhishTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $staff;

    private array $whish = ['status' => true, 'code' => null, 'collectStatus' => 'pending'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whish' => [
            'base_url' => 'https://whish.test/api', 'channel' => '1', 'secret' => 's',
            'website_url' => 'site.example', 'return_url' => 'https://app.example', 'user_agent' => 'test',
        ]]);
        $agency = Agency::create(['name' => 'A']);
        $this->client = Client::create(['agency_id' => $agency->id, 'name' => 'C']);
        $this->staff = User::factory()->create();
        AgencyMember::create(['agency_id' => $agency->id, 'user_id' => $this->staff->id, 'role' => 'admin']);
        Http::fake([
            'whish.test/api/payment/whish' => Http::response(['status' => true, 'code' => null, 'data' => ['collectUrl' => 'https://whish.money/pay/abc']]),
            'whish.test/api/payment/collect/status' => fn () => Http::response([
                'status' => $this->whish['status'], 'code' => $this->whish['code'],
                'data' => $this->whish['status'] ? ['collectStatus' => $this->whish['collectStatus']] : null,
            ]),
        ]);
    }

    private function whishSays(string $collectStatus): void
    {
        $this->whish = ['status' => true, 'code' => null, 'collectStatus' => $collectStatus];
    }

    private function checkout(float $amount = 25): string
    {
        Sanctum::actingAs($this->staff);

        return $this->postJson("/api/clients/{$this->client->id}/wallet/whish", ['amount' => $amount])
            ->assertOk()->assertJsonPath('collectUrl', 'https://whish.money/pay/abc')->json('externalId');
    }

    public function test_checkout_sends_whish_the_amount_and_our_urls(): void
    {
        $this->whishSays('pending');
        $id = $this->checkout(12.5);

        Http::assertSent(fn ($r) => $r->url() === 'https://whish.test/api/payment/whish'
            && $r['amount'] === '12.50' && $r['currency'] === 'USD' && $r['externalId'] === $id
            && str_contains($r['successCallbackUrl'], "externalId={$id}")
            && $r['successRedirectUrl'] === "https://app.example/wallet?whish={$id}"
            && $r->header('websiteUrl')[0] === 'site.example');
        $this->assertSame('created', WhishPayment::find($id)->status);
    }

    public function test_callback_credits_once_only_after_whish_confirms(): void
    {
        $this->whishSays('success');
        $id = $this->checkout(25);

        $this->get("/api/whish/callback?externalId={$id}")->assertOk()->assertSee('success');
        $this->get("/api/whish/callback?externalId={$id}")->assertOk(); // Whish retries
        $this->postJson("/api/clients/{$this->client->id}/wallet/whish/{$id}/check")->assertJsonPath('status', 'success');

        $this->assertEquals(25, (float) Wallet::find($this->client->id)->balance);
        $this->assertSame(1, WalletEntry::where('provider', 'whish')->where('provider_ref', $id)->count());
    }

    public function test_pending_and_failed_credit_nothing(): void
    {
        $this->whishSays('pending');
        $id = $this->checkout();
        $this->get("/api/whish/callback?externalId={$id}")->assertSee('created');

        $this->whishSays('failed');
        $this->get("/api/whish/callback?externalId={$id}")->assertSee('failed');

        $this->assertEquals(0, (float) Wallet::find($this->client->id)->balance);
        $this->assertSame(0, WalletEntry::count());
    }

    public function test_whish_unsure_leaves_payment_open(): void
    {
        $this->whishSays('pending');
        $id = $this->checkout();
        $this->whish = ['status' => false, 'code' => 500, 'collectStatus' => null];

        $this->get("/api/whish/callback?externalId={$id}")->assertSee('created');
        $this->assertSame('created', WhishPayment::find($id)->status);
    }

    public function test_bad_amounts_are_refused_before_calling_whish(): void
    {
        Sanctum::actingAs($this->staff);
        foreach ([0.5, 1.005, '10', null] as $bad) {
            $this->postJson("/api/clients/{$this->client->id}/wallet/whish", ['amount' => $bad])->assertStatus(422);
        }
        Http::assertNothingSent();
    }

    public function test_other_agencies_and_other_clients_users_are_refused(): void
    {
        $this->whishSays('pending');
        $outsider = User::factory()->create();
        Sanctum::actingAs($outsider);
        $this->getJson("/api/clients/{$this->client->id}/wallet")->assertForbidden();

        // A client user only sees their own client.
        $otherClient = Client::create(['agency_id' => $this->client->agency_id, 'name' => 'Other']);
        $clientUser = User::factory()->create();
        AgencyMember::create(['agency_id' => $this->client->agency_id, 'user_id' => $clientUser->id, 'role' => 'client', 'client_id' => $otherClient->id]);
        Sanctum::actingAs($clientUser);
        $this->getJson("/api/clients/{$this->client->id}/wallet")->assertForbidden();
        $this->getJson("/api/clients/{$otherClient->id}/wallet")->assertOk();
    }

    public function test_no_token_is_a_401_even_without_json_accept_header(): void
    {
        $this->get("/api/clients/{$this->client->id}/wallet")->assertUnauthorized();
    }

    public function test_cannot_check_another_clients_payment(): void
    {
        $this->whishSays('success');
        $id = $this->checkout();
        $otherClient = Client::create(['agency_id' => $this->client->agency_id, 'name' => 'Other']);

        $this->postJson("/api/clients/{$otherClient->id}/wallet/whish/{$id}/check")->assertNotFound();
        $this->assertEquals(0, (float) Wallet::find($this->client->id)->balance);
    }

    public function test_ledger_entries_cannot_be_edited_or_deleted(): void
    {
        Ledger::apply($this->client->id, '10.00', 'topup', 'manual', 'R-2');
        $this->expectExceptionMessage('append-only');
        WalletEntry::query()->update(['note' => 'changed']);
    }

    public function test_ledger_never_goes_negative(): void
    {
        Ledger::apply($this->client->id, '10.00', 'topup', 'manual', 'R-1');
        $this->expectException(RuntimeException::class);
        Ledger::apply($this->client->id, '-10.01', 'request');
    }
}
