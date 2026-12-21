<?php

namespace Tests\Feature;

use App\Modules\Money\Models\TopupRequest;
use App\Modules\Wallet\Models\WalletEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class MoneyTopupTest extends MoneyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->adAccount('7001');
        $this->bcAccount('7001');
        DB::table('agency_wallet_settings')->insert(['agency_id' => $this->agency->id, 'commission_percent' => 2, 'flat_fee' => 1, 'min_topup' => 10]);
        $this->fundWallet('100.00');
        $this->tiktokCurrency('USD');
    }

    private string $currency = 'USD';

    private function tiktokCurrency(string $c): void
    {
        $this->currency = $c;
        Http::fake(['business-api.tiktok.com/open_api/v1.3/advertiser/info/*' => fn () => Http::response(['code' => 0, 'data' => ['list' => [['currency' => $this->currency]]]])]);
    }

    private function create(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/topup-requests/create', $over + ['clientId' => $this->client->id, 'advertiserId' => '7001', 'amount' => 50, 'note' => 'please']);
    }

    public function test_creating_a_request_charges_amount_and_fee_in_one_step(): void
    {
        $this->as($this->clientUser)->create()->assertOk()
            ->assertJsonPath('routed', true)->assertJsonPath('request.status', 'pending')->assertJsonPath('request.fee', '2.00')->assertJsonPath('request.currency', 'USD');

        $this->assertSame('48.00', $this->balance()); // 100 - (50 + 2% + 1)
        $r = TopupRequest::firstOrFail();
        $e = WalletEntry::findOrFail($r->wallet_entry_id);
        $this->assertSame('-52.00', $e->amount);
        $this->assertSame('request', $e->kind);
        $this->assertSame($r->id, $e->request_id);
        $this->assertSame($this->agency->id, $r->funding_agency_id);
        $this->assertSame('Client One', $r->client_name);
        Http::assertSent(fn ($req) => str_contains($req->url(), '/advertiser/info/') && $req->header('Access-Token')[0] === 'tok-account');
    }

    public function test_the_account_currency_must_match_the_wallet(): void
    {
        $this->tiktokCurrency('EUR');
        $this->as($this->clientUser)->create()->assertStatus(400)->assertJsonPath('code', 'currency_mismatch');
        $this->assertSame('100.00', $this->balance());
        $this->assertSame(0, TopupRequest::count());
    }

    public function test_not_enough_money_below_minimum_and_validation_change_nothing(): void
    {
        $this->as($this->clientUser);
        $this->create(['amount' => 99])->assertStatus(400)->assertJsonPath('code', 'insufficient_funds'); // 99 + 2.98 > 100
        $this->create(['amount' => 5])->assertStatus(400)->assertJsonPath('code', 'below_minimum');
        foreach ([0, -1, 1.234, 1001, '50', null] as $bad) {
            $this->create(['amount' => $bad])->assertStatus(400);
        }
        $this->create(['advertiserId' => '9999'])->assertNotFound();
        $this->assertSame('100.00', $this->balance());
        $this->assertSame(0, TopupRequest::count());
        $this->assertSame(1, $this->entries()); // only the seed credit
    }

    public function test_only_one_open_request_per_ad_account_and_no_second_debit(): void
    {
        $this->as($this->clientUser)->create(['amount' => 20])->assertOk();
        $this->create(['amount' => 20])->assertStatus(409)->assertJsonPath('code', 'already_pending');
        $this->assertSame('78.60', $this->balance()); // 100 - (20 + 0.4 + 1)
        $this->assertSame(2, $this->entries());
        $this->assertSame(1, TopupRequest::count());
    }

    public function test_the_database_refuses_a_second_open_request_and_bad_rows(): void
    {
        $row = ['client_id' => $this->client->id, 'funding_agency_id' => $this->agency->id, 'advertiser_id' => '7001', 'amount' => 10];
        TopupRequest::create($row + ['status' => 'approving']);
        foreach ([$row, ['amount' => 0] + $row, ['amount' => 100001, 'advertiser_id' => 'x'] + $row, ['status' => 'bogus', 'advertiser_id' => 'y'] + $row] as $bad) {
            try {
                DB::transaction(fn () => TopupRequest::create($bad));
                $this->fail('database accepted '.json_encode($bad));
            } catch (\Illuminate\Database\QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_cancel_refunds_everything_once(): void
    {
        $this->as($this->clientUser)->create()->assertOk();
        $id = TopupRequest::firstOrFail()->id;

        $this->postJson('/api/topup-requests/cancel', ['requestId' => $id])->assertOk()->assertJson(['success' => true, 'status' => 'cancelled']);
        $this->assertSame('100.00', $this->balance());
        $r = TopupRequest::findOrFail($id);
        $this->assertSame('cancelled', $r->status);
        $this->assertSame('52.00', WalletEntry::findOrFail($r->refund_entry_id)->amount);

        $this->postJson('/api/topup-requests/cancel', ['requestId' => $id])->assertStatus(409);
        $this->postJson('/api/topup-requests/decline', ['requestId' => $id])->assertForbidden(); // clientUser is not agency staff
        $this->assertSame('100.00', $this->balance());
        $this->assertSame(3, $this->entries());
        // the account is free again
        $this->create()->assertOk();
    }

    public function test_the_funding_agency_declines_and_the_client_is_refunded(): void
    {
        $this->as($this->clientUser)->create()->assertOk();
        $id = TopupRequest::firstOrFail()->id;

        $this->as($this->admin)->postJson('/api/topup-requests/decline', ['requestId' => $id])->assertOk()->assertJson(['status' => 'declined']);
        $this->assertSame('100.00', $this->balance());
        $this->assertSame($this->admin->id, TopupRequest::firstOrFail()->decided_by);
    }

    public function test_requests_in_flight_cannot_be_cancelled_or_declined(): void
    {
        $this->as($this->clientUser)->create()->assertOk();
        $r = TopupRequest::firstOrFail();
        $r->update(['status' => 'approving']);

        $this->postJson('/api/topup-requests/cancel', ['requestId' => $r->id])->assertStatus(409);
        $this->as($this->admin)->postJson('/api/topup-requests/decline', ['requestId' => $r->id])->assertStatus(409);
        $this->assertSame('48.00', $this->balance());
    }

    public function test_who_may_touch_a_request(): void
    {
        $this->as($this->clientUser)->create()->assertOk();
        $id = TopupRequest::firstOrFail()->id;

        // staff without the funding permission, viewers and other agencies cannot decline
        foreach ([$this->limited, $this->viewer, $this->outsider, $this->clientUser] as $u) {
            $this->as($u)->postJson('/api/topup-requests/decline', ['requestId' => $id])->assertForbidden();
        }
        // another client's login / another agency cannot cancel
        $this->as($this->outsider)->postJson('/api/topup-requests/cancel', ['requestId' => $id])->assertForbidden();
        $other = $this->member($this->agency, 'client', null, $this->client2);
        $this->as($other)->postJson('/api/topup-requests/cancel', ['requestId' => $id])->assertForbidden();
        // ... nor create for or read someone else's client
        $this->postJson('/api/topup-requests/create', ['clientId' => $this->client->id, 'advertiserId' => '7001', 'amount' => 20])->assertForbidden();
        $this->getJson('/api/topup-requests?clientId='.$this->client->id)->assertForbidden();
        $this->as($this->outsider)->getJson('/api/topup-requests?agencyId='.$this->agency->id)->assertForbidden();
        $this->assertSame('pending', TopupRequest::firstOrFail()->status);
        $this->assertSame('48.00', $this->balance());

        $this->as($this->clientUser)->postJson('/api/topup-requests/cancel', ['requestId' => 'not-a-uuid'])->assertNotFound();
    }

    public function test_listing_and_routing(): void
    {
        DB::table('bc_connections')->insert(['agency_id' => $this->agency->id, 'access_token' => 'x', 'max_transfer' => 300]);
        $this->as($this->clientUser)->postJson('/api/topup-requests/routing', ['clientId' => $this->client->id, 'advertiserId' => '7001'])
            ->assertOk()->assertExactJson(['routed' => true, 'maxAmount' => 300]);
        $this->create(['amount' => 301])->assertStatus(400);
        $this->create()->assertOk();
        $this->getJson('/api/topup-requests?clientId='.$this->client->id.'&advertiserId=7001')->assertOk()->assertJsonCount(1);
        $this->as($this->admin)->getJson('/api/topup-requests?agencyId='.$this->agency->id.'&status=pending')->assertOk()->assertJsonCount(1);
        $this->getJson('/api/topup-requests?agencyId='.$this->agency->id.'&status=approved')->assertOk()->assertJsonCount(0);

        // an account nobody on the platform funds: the user pays TikTok directly
        DB::table('bc_accounts')->delete();
        $this->as($this->clientUser)->postJson('/api/topup-requests/routing', ['clientId' => $this->client->id, 'advertiserId' => '7001'])
            ->assertOk()->assertExactJson(['routed' => false, 'maxAmount' => null]);
        $this->postJson('/api/topup-requests/create', ['clientId' => $this->client->id, 'advertiserId' => '7001', 'amount' => 20])->assertOk()->assertExactJson(['routed' => false]);
    }

    public function test_a_shared_account_goes_to_the_requesters_own_agency_never_a_guess(): void
    {
        $this->bcAccount('7001', $this->other, '2220002');
        $this->as($this->clientUser)->create(['amount' => 20])->assertOk();
        $this->assertSame($this->agency->id, TopupRequest::firstOrFail()->funding_agency_id);

        // two other agencies, none of them the client's own: unrouted
        TopupRequest::query()->delete();
        DB::table('bc_accounts')->where('agency_id', $this->agency->id)->delete();
        $third = \App\Models\Agency::create(['name' => 'C']);
        $this->bcAccount('7001', $third, '3330003');
        $this->postJson('/api/topup-requests/routing', ['clientId' => $this->client->id, 'advertiserId' => '7001'])->assertJson(['routed' => false]);
    }

    public function test_notice_for_the_funding_agency_when_a_notifications_table_exists(): void
    {
        $this->as($this->clientUser)->create()->assertOk();
        if (\Illuminate\Support\Facades\Schema::hasColumn('notifications', 'agency_id')) {
            $this->assertSame('topup_request', DB::table('notifications')->where('agency_id', $this->agency->id)->value('type'));
        } else {
            $this->markTestSkipped('notifications table (leads module) not present');
        }
    }
}
