<?php

namespace Tests\Feature;

use App\Modules\Money\Models\WalletPayment;
use App\Modules\Wallet\Ledger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class MoneyWalletPaymentsTest extends MoneyTestCase
{
    private function record(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/wallet/record-payment', $over + [
            'agencyId' => $this->agency->id, 'referenceCode' => $this->walletCode(), 'amount' => 100,
            'bankReference' => 'BANK-1', 'idempotencyKey' => 'key-1',
        ]);
    }

    public function test_staff_payment_under_the_threshold_credits_the_wallet_at_once(): void
    {
        $this->as($this->admin)->record()->assertOk()
            ->assertJson(['balance' => 100, 'duplicate' => false, 'status' => 'approved', 'pendingApproval' => false]);

        $p = WalletPayment::firstOrFail();
        $this->assertSame('100.00', $this->balance());
        $this->assertNotNull($p->entry_id);
        $this->assertSame('BANK-1', DB::table('wallet_entries')->where('id', $p->entry_id)->value('provider_ref'));
    }

    public function test_retrying_the_same_payment_credits_once(): void
    {
        $this->as($this->admin)->record()->assertOk();
        $this->record()->assertOk()->assertJson(['duplicate' => true, 'balance' => 100]);
        // same bank reference under a different form key is still the same payment
        $this->record(['idempotencyKey' => 'key-2'])->assertOk()->assertJson(['duplicate' => true]);
        // no bank reference: the key itself is the reference
        $this->record(['bankReference' => null, 'idempotencyKey' => 'only-key'])->assertOk()->assertJson(['duplicate' => false, 'balance' => 200]);
        $this->record(['bankReference' => null, 'idempotencyKey' => 'only-key'])->assertJson(['duplicate' => true, 'balance' => 200]);

        $this->assertSame('200.00', $this->balance());
        $this->assertSame(2, $this->entries());
        $this->assertSame(2, WalletPayment::count());
    }

    public function test_a_reference_credited_before_the_register_is_not_credited_again(): void
    {
        Ledger::apply($this->client->id, '40.00', 'topup', 'manual', 'OLD-REF');

        $this->as($this->admin)->record(['bankReference' => 'OLD-REF'])->assertOk()
            ->assertJson(['duplicate' => true, 'status' => 'rejected', 'balance' => 40]);
        $this->assertSame('40.00', $this->balance());
        $this->assertSame('rejected', WalletPayment::firstOrFail()->status);
    }

    public function test_a_large_payment_from_staff_waits_for_the_owner_who_is_someone_else(): void
    {
        $this->as($this->admin)->record(['amount' => 600])->assertOk()
            ->assertJson(['status' => 'pending', 'pendingApproval' => true, 'balance' => 0]);
        $id = WalletPayment::firstOrFail()->id;
        $this->assertSame('0.00', $this->balance());

        // a staff member cannot decide (owner only)
        $this->postJson('/api/wallet/decide-payment', ['agencyId' => $this->agency->id, 'paymentId' => $id, 'approve' => true])->assertForbidden();
        $this->assertSame('0.00', $this->balance());

        $this->as($this->owner)->postJson('/api/wallet/decide-payment', ['agencyId' => $this->agency->id, 'paymentId' => $id, 'approve' => true])
            ->assertOk()->assertJson(['status' => 'approved']);
        $this->assertSame('600.00', $this->balance());

        // deciding twice never credits twice
        $this->postJson('/api/wallet/decide-payment', ['agencyId' => $this->agency->id, 'paymentId' => $id, 'approve' => true])->assertStatus(409);
        $this->assertSame('600.00', $this->balance());
        $this->assertSame(1, $this->entries());
    }

    public function test_the_owner_never_approves_a_payment_they_recorded(): void
    {
        $p = WalletPayment::create([
            'agency_id' => $this->agency->id, 'client_id' => $this->client->id, 'amount' => '900.00', 'reference' => 'X-1',
            'status' => 'pending', 'recorded_by' => $this->owner->id,
        ]);

        $this->as($this->owner)->postJson('/api/wallet/decide-payment', ['agencyId' => $this->agency->id, 'paymentId' => $p->id, 'approve' => true])
            ->assertForbidden()->assertJsonPath('error', 'Someone else must approve a payment you recorded');
        $this->assertSame('0.00', $this->balance());
    }

    public function test_rejecting_credits_nothing_and_frees_the_reference(): void
    {
        $this->as($this->admin)->record(['amount' => 700])->assertOk();
        $id = WalletPayment::firstOrFail()->id;
        $this->as($this->owner)->postJson('/api/wallet/decide-payment', ['agencyId' => $this->agency->id, 'paymentId' => $id, 'approve' => false])
            ->assertOk()->assertJson(['status' => 'rejected']);
        $this->assertSame('0.00', $this->balance());

        // the same bank reference can be recorded again after a rejection
        $this->as($this->owner)->record(['amount' => 700])->assertOk()->assertJson(['status' => 'approved', 'balance' => 700]);
    }

    public function test_the_owner_credits_large_payments_directly(): void
    {
        $this->as($this->owner)->record(['amount' => 5000])->assertOk()->assertJson(['status' => 'approved', 'balance' => 5000]);
    }

    public function test_pending_approval_cannot_credit_a_reference_that_got_credited_meanwhile(): void
    {
        $this->as($this->admin)->record(['amount' => 600, 'bankReference' => 'RACE'])->assertOk();
        Ledger::apply($this->client->id, '5.00', 'topup', 'manual', 'RACE');
        $id = WalletPayment::firstOrFail()->id;

        $this->as($this->owner)->postJson('/api/wallet/decide-payment', ['agencyId' => $this->agency->id, 'paymentId' => $id, 'approve' => true])
            ->assertStatus(409);
        $this->assertSame('5.00', $this->balance());
        $this->assertSame('pending', WalletPayment::firstOrFail()->status);
    }

    public function test_daily_cap_counts_pending_and_approved_payments(): void
    {
        $this->as($this->owner)->postJson('/api/wallet/set-limits', ['agencyId' => $this->agency->id, 'maxDailyTransfer' => 100, 'paymentApprovalOver' => 50, 'paymentDailyCap' => 1000])->assertOk();

        $this->record(['amount' => 600, 'bankReference' => 'A', 'idempotencyKey' => 'a'])->assertOk();
        $this->record(['amount' => 500, 'bankReference' => 'B', 'idempotencyKey' => 'b'])->assertStatus(409)->assertJsonPath('code', 'invalid');
        $this->record(['amount' => 400, 'bankReference' => 'C', 'idempotencyKey' => 'c'])->assertOk(); // exactly at the cap
        $this->assertSame('1000.00', $this->balance());
        $this->assertSame(2, WalletPayment::count());
    }

    public function test_only_the_owner_sets_limits_and_they_are_validated(): void
    {
        $body = ['agencyId' => $this->agency->id, 'maxDailyTransfer' => 2000, 'paymentApprovalOver' => 0, 'paymentDailyCap' => 3000];
        $this->as($this->admin)->postJson('/api/wallet/set-limits', $body)->assertForbidden()->assertJsonPath('error', 'Only the agency owner can do this');

        $this->as($this->owner)->postJson('/api/wallet/set-limits', $body)->assertOk();
        $this->assertSame('2000.00', DB::table('agency_limits')->value('max_daily_transfer'));
        $this->getJson('/api/wallet/limits?agencyId='.$this->agency->id)->assertOk()->assertJson(['paymentApprovalOver' => 0, 'paymentDailyCap' => 3000]);

        foreach ([['maxDailyTransfer' => 0], ['maxDailyTransfer' => 2_000_000], ['paymentApprovalOver' => -1], ['paymentDailyCap' => 1.234], ['paymentDailyCap' => 'lots']] as $bad) {
            $this->postJson('/api/wallet/set-limits', $bad + $body)->assertStatus(400)->assertJsonPath('code', 'invalid');
        }
        $this->assertSame('2000.00', DB::table('agency_limits')->value('max_daily_transfer'));
    }

    public function test_who_may_record_payments(): void
    {
        foreach ([$this->limited, $this->viewer, $this->clientUser, $this->outsider] as $u) {
            $this->as($u)->record()->assertForbidden();
            $this->postJson('/api/wallet/lookup', ['agencyId' => $this->agency->id, 'referenceCode' => $this->walletCode()])->assertForbidden();
        }
        $this->assertSame(0, WalletPayment::count());
        $this->assertSame('0.00', $this->balance());
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/wallet/record-payment', [])->assertUnauthorized();
    }

    public function test_another_agency_cannot_credit_a_wallet_it_does_not_serve(): void
    {
        // the outsider owns agency B and may use /wallet for B, but client One belongs to A and no BC of B funds it
        $this->as($this->outsider)->postJson('/api/wallet/record-payment', [
            'agencyId' => $this->other->id, 'referenceCode' => $this->walletCode(), 'amount' => 10, 'idempotencyKey' => 'k',
        ])->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->assertSame('0.00', $this->balance());

        // an agency whose Business Center funds the client's ad account may
        $this->adAccount('7001');
        $this->bcAccount('7001', $this->other);
        $this->postJson('/api/wallet/record-payment', [
            'agencyId' => $this->other->id, 'referenceCode' => $this->walletCode(), 'amount' => 10, 'idempotencyKey' => 'k',
        ])->assertOk()->assertJson(['balance' => 10]);
    }

    public function test_cannot_decide_another_agencys_payment(): void
    {
        $this->as($this->admin)->record(['amount' => 600])->assertOk();
        $id = WalletPayment::firstOrFail()->id;
        $this->as($this->outsider)->postJson('/api/wallet/decide-payment', ['agencyId' => $this->other->id, 'paymentId' => $id, 'approve' => true])
            ->assertNotFound();
        $this->assertSame('0.00', $this->balance());
    }

    public function test_validation(): void
    {
        $this->as($this->admin);
        $this->record(['referenceCode' => 'w-abc'])->assertStatus(400)->assertJsonPath('code', 'invalid');
        $this->record(['referenceCode' => 'W-ZZZZZZ'])->assertNotFound();
        foreach ([0, -5, 0.001, 10001, '50', null] as $amount) {
            $this->record(['amount' => $amount])->assertStatus(400)->assertJsonPath('code', 'invalid');
        }
        $this->record(['idempotencyKey' => ''])->assertStatus(400);
        $this->record(['idempotencyKey' => str_repeat('k', 101)])->assertStatus(400);
        $this->record(['bankReference' => str_repeat('b', 101)])->assertStatus(400);
        $this->postJson('/api/wallet/nope', ['agencyId' => $this->agency->id])->assertStatus(400);
        $this->postJson('/api/wallet/record-payment', ['referenceCode' => $this->walletCode()])->assertStatus(400)->assertJsonPath('error', 'agencyId is required');
        $this->assertSame(0, WalletPayment::count());
    }

    public function test_lookup_returns_the_client_for_a_code(): void
    {
        $this->as($this->admin)->postJson('/api/wallet/lookup', ['agencyId' => $this->agency->id, 'referenceCode' => $this->walletCode()])
            ->assertOk()->assertExactJson(['clientName' => 'Client One', 'balance' => 0, 'currency' => 'USD']);
    }

    public function test_the_database_itself_refuses_bad_payments(): void
    {
        $row = ['agency_id' => $this->agency->id, 'client_id' => $this->client->id, 'reference' => 'R', 'status' => 'approved', 'recorded_by' => $this->owner->id, 'decided_by' => $this->owner->id];
        foreach ([['amount' => 0], ['amount' => -1], ['amount' => 5, 'status' => 'bogus'], ['amount' => 5, 'status' => 'approved', 'decided_by' => null]] as $bad) {
            try {
                DB::transaction(fn () => WalletPayment::create($bad + $row));
                $this->fail('database accepted '.json_encode($bad));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        WalletPayment::create(['amount' => 5] + $row);
        $this->expectException(QueryException::class); // a bank reference counts once
        WalletPayment::create(['amount' => 5] + $row);
    }

    public function test_info_and_quote(): void
    {
        $this->fundWallet('30.00');
        $this->adAccount('7001');
        $this->bcAccount('7001');
        DB::table('agency_wallet_settings')->insert(['agency_id' => $this->agency->id, 'commission_percent' => 5, 'flat_fee' => 1, 'min_topup' => 10]);

        $this->as($this->clientUser)->postJson('/api/wallet/info', ['clientId' => $this->client->id])->assertOk()
            ->assertJsonPath('balance', 30)->assertJsonPath('fundingAgencyId', $this->agency->id)
            ->assertJsonPath('settings.commissionPercent', 5)->assertJsonPath('referenceCode', $this->walletCode());

        $this->postJson('/api/wallet/quote', ['clientId' => $this->client->id, 'advertiserId' => '7001', 'amount' => 20])->assertOk()
            ->assertJson(['routed' => true, 'fee' => 2, 'total' => 22, 'enough' => true, 'minTopup' => 10]);
        $this->postJson('/api/wallet/quote', ['clientId' => $this->client->id, 'advertiserId' => '7001', 'amount' => 40])->assertOk()
            ->assertJson(['fee' => 3, 'total' => 43, 'enough' => false]);
        $this->postJson('/api/wallet/quote', ['clientId' => $this->client->id, 'advertiserId' => '9999', 'amount' => 20])->assertNotFound();
        $this->postJson('/api/wallet/quote', ['clientId' => $this->client->id, 'advertiserId' => '7001', 'amount' => 1.234])->assertStatus(400);

        // other client's wallet, and a client-role user of a different client
        $this->postJson('/api/wallet/info', ['clientId' => $this->client2->id])->assertForbidden();
        $this->as($this->outsider)->postJson('/api/wallet/info', ['clientId' => $this->client->id])->assertForbidden();
        $this->getJson('/api/wallet/entries?clientId='.$this->client->id)->assertForbidden();
        $this->as($this->clientUser)->getJson('/api/wallet/entries?clientId='.$this->client->id)->assertOk()->assertJsonPath('0.amount', '30.00');
    }

    public function test_settings_are_for_owners_and_admins_only(): void
    {
        $body = ['agencyId' => $this->agency->id, 'commissionPercent' => 3.5, 'flatFee' => 0.5, 'minTopup' => 20, 'paymentInstructions' => 'IBAN ...'];
        foreach ([$this->viewer, $this->clientUser, $this->outsider] as $u) {
            $this->as($u)->putJson('/api/wallet/settings', $body)->assertForbidden();
            $this->getJson('/api/wallet/settings?agencyId='.$this->agency->id)->assertForbidden();
        }
        $this->as($this->admin)->putJson('/api/wallet/settings', $body)->assertOk();
        $this->getJson('/api/wallet/settings?agencyId='.$this->agency->id)->assertOk()->assertJson(['commissionPercent' => 3.5, 'minTopup' => 20]);
        $this->putJson('/api/wallet/settings', ['commissionPercent' => 51] + $body)->assertStatus(422);
        $this->putJson('/api/wallet/settings', ['minTopup' => 0] + $body)->assertStatus(422);
    }

    public function test_actions_can_also_arrive_in_the_body(): void
    {
        $this->adAccount('7001');
        $this->as($this->clientUser)->postJson('/api/wallet', ['action' => 'info', 'clientId' => $this->client->id])->assertOk()->assertJsonPath('hasAdAccount', true);
        $this->postJson('/api/wallet', ['action' => 'nope'])->assertStatus(400);
        $this->postJson('/api/topup-requests', ['action' => 'nope'])->assertStatus(400);
        $this->postJson('/api/tiktok-bc', ['action' => 'nope', 'agencyId' => $this->agency->id])->assertStatus(400);
        $this->as($this->viewer)->postJson('/api/tiktok-bc', ['action' => 'balances', 'agencyId' => $this->agency->id])->assertForbidden();
    }
}
