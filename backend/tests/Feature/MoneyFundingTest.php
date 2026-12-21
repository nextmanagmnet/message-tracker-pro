<?php

namespace Tests\Feature;

use App\Modules\Money\Models\BcConnection;
use App\Modules\Money\Models\FundTransfer;
use App\Modules\Money\Models\TopupRequest;
use App\Modules\Money\Support\Tokens;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// TikTok Business Center funding. Every TikTok call is faked: nothing leaves this process.
class MoneyFundingTest extends MoneyTestCase
{
    private const T = 'https://business-api.tiktok.com/open_api/v1.3';

    /** What the faked TikTok does on /bc/transfer/: 'sent' | 'failed' | 'cut'. */
    private string $transfer = 'sent';

    private int $sent = 0;

    /** @var array what the faked token endpoint answers */
    private array|string $oauth = ['code' => 0, 'data' => ['access_token' => 'new-token', 'refresh_token' => 'ref', 'access_token_expire_in' => 3600]];

    private array $bcs;

    protected function setUp(): void
    {
        parent::setUp();
        config(['money.tiktok' => ['app_id' => 'app', 'secret' => 'sec']]);
        $this->bcs = [['bc_info' => ['bc_id' => '1110001', 'name' => 'Main BC'], 'user_role' => 'ADMIN', 'ext_user_role' => ['finance_role' => 'MANAGER']]];
        Http::fake([
            self::T.'/oauth2/access_token/' => fn () => is_array($this->oauth) ? Http::response($this->oauth) : Http::response($this->oauth, 403),
            self::T.'/bc/get/*' => fn () => Http::response(['code' => 0, 'data' => ['list' => $this->bcs]]),
            self::T.'/advertiser/balance/get/*' => Http::response(['code' => 0, 'data' => ['advertiser_account_list' => [
                ['advertiser_id' => '7001', 'advertiser_name' => 'Shop', 'account_balance' => 5, 'currency' => 'USD', 'min_transferable_amount' => 5],
            ], 'page_info' => ['total_page' => 1]]]),
            self::T.'/bc/balance/get/*' => Http::response(['code' => 0, 'data' => ['valid_account_balance' => 900.5, 'currency' => 'USD']]),
            self::T.'/bc/asset/get/*' => Http::response(['code' => 0, 'data' => ['list' => [['asset_id' => '7001', 'asset_name' => 'Shop', 'asset_role' => 'ADMIN']], 'page_info' => ['total_number' => 1]]]),
            self::T.'/oauth2/advertiser/get/*' => Http::response(['code' => 0, 'data' => ['list' => [['advertiser_id' => '7001']]]]),
            self::T.'/bc/transfer/' => function () {
                $this->sent++;
                if ($this->transfer === 'cut') {
                    throw new ConnectionException('timed out');
                }

                return Http::response($this->transfer === 'sent' ? ['code' => 0, 'message' => 'OK', 'request_id' => 'tt-1'] : ['code' => 40002, 'message' => 'Insufficient BC balance']);
            },
        ]);
        $this->connect();
    }

    private function connect(?array $selected = null, string $maxTransfer = '1000.00'): BcConnection
    {
        return BcConnection::create(['agency_id' => $this->agency->id, 'access_token' => 'agency-token', 'max_transfer' => $maxTransfer, 'selected_bc_ids' => $selected]);
    }

    private function bc(string $action, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/tiktok-bc/{$action}", $body + ['agencyId' => $this->agency->id]);
    }

    private function transfers(): int
    {
        return $this->sent;
    }

    public function test_only_agency_staff_with_the_funding_permission_may_use_it(): void
    {
        foreach ([$this->limited, $this->viewer, $this->clientUser, $this->outsider] as $u) {
            $this->as($u);
            foreach (['balances', 'fund', 'callback', 'disconnect', 'select-bcs', 'resolve-request'] as $action) {
                $res = $this->bc($action, ['advertiserId' => '7001', 'amount' => 10, 'code' => 'c', 'bcIds' => ['1110001'], 'requestId' => 'x', 'outcome' => 'failed']);
                $this->assertSame(403, $res->status(), "{$u->id} {$action}");
            }
            // reads follow the old RLS rule: any owner/admin of the agency (even without "funding"), nobody else
            $this->getJson('/api/tiktok-bc/transfers?agencyId='.$this->agency->id)->assertStatus($u === $this->limited ? 200 : 403);
        }
        $this->assertNotNull(BcConnection::first());
        $this->assertSame(0, $this->transfers());
        $this->app['auth']->forgetGuards();
        $this->bc('fund')->assertUnauthorized();
        $this->as($this->admin)->postJson('/api/tiktok-bc/bogus', ['agencyId' => $this->agency->id])->assertNotFound();
    }

    public function test_connecting_stores_the_token_encrypted_and_never_returns_it(): void
    {
        BcConnection::query()->delete();
        $this->as($this->owner)->bc('callback', ['code' => 'auth-code'])->assertOk()
            ->assertExactJson(['success' => true, 'bcId' => null, 'businessCenters' => 1, 'needsChoice' => false]);

        $raw = DB::table('bc_connections')->first();
        $this->assertNotSame('new-token', $raw->access_token);
        $this->assertSame('new-token', BcConnection::first()->access_token);
        $this->assertNull($raw->selected_bc_ids);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/oauth2/access_token/') && $r['auth_code'] === 'auth-code' && $r['app_id'] === 'app');
        $this->getJson('/api/tiktok-bc/connection?agencyId='.$this->agency->id)->assertOk()->assertJsonMissingPath('access_token')->assertJsonMissingPath('refresh_token');
    }

    public function test_connecting_refreshes_tokens_of_linked_accounts_and_needs_a_choice_with_several_bcs(): void
    {
        $this->adAccount('7001');
        DB::table('tiktok_accounts')->update(['managed_by_agency_id' => $this->agency->id]);
        $this->bcs[] = ['bc_info' => ['bc_id' => '2220002', 'name' => 'Second'], 'ext_user_role' => ['finance_role' => 'MANAGER']];

        $this->as($this->owner)->bc('callback', ['code' => 'c'])->assertOk()->assertJson(['needsChoice' => true]);
        $this->assertSame([], BcConnection::first()->selected_bc_ids);
        $this->assertSame('new-token', Tokens::reveal(DB::table('tiktok_accounts')->value('access_token')));

        // funding stays locked until the agency chooses
        foreach (['balances', 'bc-balances', 'fund', 'account-balance'] as $a) {
            $this->bc($a, ['advertiserId' => '7001', 'amount' => 10])->assertStatus(409)->assertJsonPath('code', 'choose_bc');
        }
        $this->assertSame(0, $this->transfers());
        $this->bc('list-bcs')->assertOk()->assertJsonPath('pending', true)->assertJsonCount(2, 'businessCenters');

        $this->bc('select-bcs', ['bcIds' => ['9999999']])->assertStatus(400); // not a BC this login has
        $this->bc('select-bcs', ['bcIds' => []])->assertStatus(400);
        $this->bc('select-bcs', ['bcIds' => ['2220002', '9999999']])->assertOk();
        $c = BcConnection::first();
        $this->assertSame(['2220002'], $c->selected_bc_ids);
        $this->assertSame('Second', $c->bc_name);
    }

    public function test_connect_failures(): void
    {
        $this->as($this->owner);
        config(['money.tiktok' => ['app_id' => null, 'secret' => null]]);
        $this->bc('callback', ['code' => 'c'])->assertStatus(400);
        config(['money.tiktok' => ['app_id' => 'a', 'secret' => 's']]);
        $this->oauth = ['code' => 40100, 'message' => 'bad code'];
        $this->bc('callback', ['code' => 'c'])->assertStatus(400)->assertJsonPath('details', 'bad code');
        $this->oauth = 'Access denied';
        $this->bc('callback', ['code' => 'c'])->assertStatus(502)->assertJsonPath('code', 'tiktok_refused');
        $this->assertSame('agency-token', BcConnection::first()->access_token);
    }

    public function test_balances_are_read_remembered_and_matched_to_clients(): void
    {
        $this->adAccount('7001');
        $this->as($this->admin)->bc('balances')->assertOk()
            ->assertJsonPath('maxTransfer', 1000)->assertJsonPath('businessCenters.0.balance', 900.5)
            ->assertJsonPath('businessCenters.0.accounts.0.advertiserId', '7001')->assertJsonPath('businessCenters.0.accounts.0.clientId', $this->client->id);

        $this->assertSame('1110001', DB::table('bc_accounts')->where('agency_id', $this->agency->id)->value('bc_id'));
        $this->bc('balances')->assertOk(); // idempotent upsert
        $this->assertSame(1, DB::table('bc_accounts')->count());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/advertiser/balance/get/') && $r->header('Access-Token')[0] === 'agency-token' && $r['bc_id'] === '1110001');

        $this->bc('account-balance', ['advertiserId' => '7001'])->assertOk()
            ->assertJsonPath('account.minTransferable', 5)->assertJsonPath('bc.balance', 900.5)->assertJsonPath('bcName', 'Main BC');
        $this->bc('account-balance', ['advertiserId' => '404'])->assertNotFound();
        $this->bc('bc-balances')->assertOk()->assertJsonPath('businessCenters.0.currency', 'USD');
        $this->bc('diagnose')->assertOk()->assertJsonPath('businessCenters.list.0.assets.items.0.id', '7001')->assertJsonPath('authorizedAdAccounts.count', 1);
        $this->getJson('/api/tiktok-bc/accounts?agencyId='.$this->agency->id)->assertOk()->assertJsonCount(1);
    }

    public function test_a_bc_without_the_finance_role_is_listed_but_never_funded(): void
    {
        $this->bcs[0]['ext_user_role']['finance_role'] = 'ANALYST';
        $this->as($this->admin)->bc('balances')->assertOk()->assertJsonPath('businessCenters.0.error', 'no_finance_role');
        $this->bc('fund', ['advertiserId' => '7001', 'amount' => 10])->assertStatus(400);
        $this->assertSame(0, $this->transfers());
        $this->assertSame(0, FundTransfer::count());
    }

    public function test_a_direct_top_up_is_recorded_and_sent_once_with_a_request_id(): void
    {
        $this->adAccount('7001');
        $this->as($this->admin)->bc('fund', ['advertiserId' => '7001', 'amount' => 25.5])->assertOk()->assertJson(['success' => true, 'status' => 'sent']);

        $t = FundTransfer::firstOrFail();
        $this->assertSame(['sent', '25.50', '1110001', $this->client->id, $this->admin->id], [$t->status, $t->amount, $t->bc_id, $t->client_id, $t->created_by]);
        $this->assertSame('OK', $t->response['message']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/bc/transfer/') && $r['request_id'] === $t->request_id && $r['cash_amount'] == 25.5
            && $r['bc_id'] === '1110001' && $r['advertiser_id'] === '7001' && $r['transfer_type'] === 'RECHARGE');
    }

    public function test_amount_rules_for_a_top_up(): void
    {
        $this->as($this->admin);
        foreach ([0, -5, 1.234, '10', null, 1001, 4] as $bad) { // 4 is below the account's TikTok minimum of 5
            $this->bc('fund', ['advertiserId' => '7001', 'amount' => $bad])->assertStatus(400);
        }
        $this->bc('fund', ['advertiserId' => '999', 'amount' => 10])->assertStatus(400); // not under any BC
        $this->assertSame(0, $this->transfers());
        $this->assertSame(0, FundTransfer::count());
    }

    public function test_an_account_listed_by_two_business_centers_is_never_guessed(): void
    {
        $this->bcs[] = ['bc_info' => ['bc_id' => '2220002', 'name' => 'Second'], 'ext_user_role' => ['finance_role' => 'MANAGER']];
        $this->as($this->admin)->bc('fund', ['advertiserId' => '7001', 'amount' => 10])->assertStatus(400);
        $this->assertSame(0, $this->transfers());
    }

    public function test_a_rejected_transfer_is_recorded_as_failed_and_the_error_surfaced(): void
    {
        $this->transfer = 'failed';
        $this->as($this->admin)->bc('fund', ['advertiserId' => '7001', 'amount' => 10])->assertStatus(502)->assertJson(['success' => false, 'status' => 'failed', 'message' => 'Insufficient BC balance']);
        $this->assertSame('failed', FundTransfer::firstOrFail()->status);
        // a failed transfer does not block a retry
        $this->transfer = 'sent';
        $this->bc('fund', ['advertiserId' => '7001', 'amount' => 10])->assertOk();
    }

    public function test_an_unknown_result_is_never_retried_until_staff_look(): void
    {
        $this->transfer = 'cut';
        $this->as($this->admin)->bc('fund', ['advertiserId' => '7001', 'amount' => 10])->assertOk()->assertJson(['success' => false, 'status' => 'unknown']);
        $this->assertSame('unknown', FundTransfer::firstOrFail()->status);

        $this->transfer = 'sent';
        $this->bc('fund', ['advertiserId' => '7001', 'amount' => 10])->assertStatus(409)->assertJsonPath('code', 'unresolved');
        $this->assertSame(1, FundTransfer::count());
        $this->assertSame(1, $this->transfers());
    }

    public function test_the_daily_transfer_cap_counts_pending_sent_and_unknown(): void
    {
        DB::table('agency_limits')->insert(['agency_id' => $this->agency->id, 'max_daily_transfer' => 100]);
        $this->as($this->admin);
        $this->bc('fund', ['advertiserId' => '7001', 'amount' => 60])->assertOk();
        // the unresolved-window only blocks pending/unknown, so a sent transfer lets the next one start
        $this->bc('fund', ['advertiserId' => '7001', 'amount' => 41])->assertStatus(409)->assertJsonPath('code', 'daily_limit');
        $this->bc('fund', ['advertiserId' => '7001', 'amount' => 40])->assertOk();
        $this->assertSame(2, FundTransfer::count());
        // a failed transfer frees its share
        FundTransfer::where('amount', '60.00')->update(['status' => 'failed']);
        $this->bc('fund', ['advertiserId' => '7001', 'amount' => 60])->assertOk();
    }

    public function test_the_transfer_table_refuses_nonsense_and_a_repeated_request_id(): void
    {
        $row = ['agency_id' => $this->agency->id, 'advertiser_id' => '7001', 'amount' => 10, 'request_id' => '11111111-1111-4111-8111-111111111111'];
        FundTransfer::create($row);
        foreach ([$row, ['amount' => 0, 'request_id' => null] + $row, ['status' => 'bogus', 'request_id' => '22222222-2222-4222-8222-222222222222'] + $row] as $bad) {
            try {
                DB::transaction(fn () => FundTransfer::create($bad));
                $this->fail('database accepted '.json_encode($bad));
            } catch (\Illuminate\Database\QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- approving a top-up request ----

    private function request(string $amount = '50.00'): TopupRequest
    {
        $this->adAccount('7001');
        $this->bcAccount('7001');
        $this->fundWallet('100.00');
        Http::fake([self::T.'/advertiser/info/*' => Http::response(['code' => 0, 'data' => ['list' => [['currency' => 'USD']]]])]);
        $this->as($this->clientUser)->postJson('/api/topup-requests/create', ['clientId' => $this->client->id, 'advertiserId' => '7001', 'amount' => (float) $amount])->assertOk();

        return TopupRequest::firstOrFail();
    }

    public function test_approving_a_request_sends_its_amount_not_the_callers(): void
    {
        $r = $this->request('50.00');
        $this->as($this->admin)->bc('fund', ['advertiserId' => '7001', 'amount' => 999, 'requestId' => $r->id])->assertOk()->assertJson(['success' => true]);

        $r->refresh();
        $this->assertSame(['approved', $this->admin->id], [$r->status, $r->decided_by]);
        $this->assertSame(FundTransfer::firstOrFail()->id, $r->fund_transfer_id);
        $this->assertSame('50.00', FundTransfer::firstOrFail()->amount);
        $this->assertSame('50.00', $this->balance()); // charged when requested; sending does not touch the wallet again
    }

    public function test_approval_is_claimed_once_and_a_second_approve_is_refused(): void
    {
        $r = $this->request('50.00');
        $this->as($this->admin)->bc('fund', ['advertiserId' => '7001', 'requestId' => $r->id])->assertOk();
        $this->bc('fund', ['advertiserId' => '7001', 'requestId' => $r->id])->assertStatus(409);
        $this->assertSame(1, $this->transfers());
        // wrong account / other agency's request
        $this->bc('fund', ['advertiserId' => '1', 'requestId' => $r->id])->assertNotFound();
        $this->as($this->outsider)->postJson('/api/tiktok-bc/fund', ['agencyId' => $this->other->id, 'advertiserId' => '7001', 'requestId' => $r->id])->assertStatus(400); // outsider has no BC connection
    }

    public function test_a_failed_transfer_gives_the_request_back_and_decline_then_refunds(): void
    {
        $r = $this->request('50.00');
        $after = $this->balance();
        $this->transfer = 'failed';
        $this->as($this->admin)->bc('fund', ['advertiserId' => '7001', 'requestId' => $r->id])->assertStatus(502);
        $r->refresh();
        $this->assertSame(['pending', 'Insufficient BC balance'], [$r->status, $r->error]);
        $this->assertSame($after, $this->balance());

        $this->postJson('/api/topup-requests/decline', ['requestId' => $r->id])->assertOk();
        $this->assertSame('100.00', $this->balance()); // fully refunded
    }

    public function test_an_unknown_result_locks_the_request_until_staff_resolve_it(): void
    {
        $r = $this->request('50.00');
        $after = $this->balance();
        $this->transfer = 'cut';
        $this->as($this->admin)->bc('fund', ['advertiserId' => '7001', 'requestId' => $r->id])->assertOk()->assertJson(['status' => 'unknown']);
        $r->refresh();
        $this->assertSame('approving', $r->status);
        $this->assertNotNull($r->fund_transfer_id);

        // nobody can cancel or decline it, and no second request can open for the account
        $this->postJson('/api/topup-requests/decline', ['requestId' => $r->id])->assertStatus(409);
        $this->as($this->clientUser)->postJson('/api/topup-requests/cancel', ['requestId' => $r->id])->assertStatus(409);

        $this->as($this->admin)->bc('resolve-request', ['requestId' => $r->id, 'outcome' => 'maybe'])->assertStatus(400);
        $this->bc('resolve-request', ['requestId' => $r->id, 'outcome' => 'failed'])->assertOk()->assertJson(['status' => 'failed']);
        $this->assertSame('failed', $r->fresh()->status);
        $this->assertSame('failed', FundTransfer::firstOrFail()->status);
        $this->assertNotSame($after, $this->balance()); // refunded
        $this->bc('resolve-request', ['requestId' => $r->id, 'outcome' => 'failed'])->assertStatus(409); // only once
        $this->assertSame('100.00', $this->balance());
    }

    public function test_resolving_as_sent_approves_without_a_refund(): void
    {
        $r = $this->request('50.00');
        $after = $this->balance();
        $this->transfer = 'cut';
        $this->as($this->admin)->bc('fund', ['advertiserId' => '7001', 'requestId' => $r->id])->assertOk();
        $this->bc('resolve-request', ['requestId' => $r->id, 'outcome' => 'approved'])->assertOk()->assertJson(['status' => 'approved']);
        $this->assertSame('approved', $r->fresh()->status);
        $this->assertSame('sent', FundTransfer::firstOrFail()->status);
        $this->assertSame($after, $this->balance());
        $this->as($this->outsider)->postJson('/api/tiktok-bc/resolve-request', ['agencyId' => $this->other->id, 'requestId' => $r->id, 'outcome' => 'failed'])->assertNotFound(); // someone else's request
    }

    public function test_a_request_is_released_when_nothing_could_be_sent(): void
    {
        $r = $this->request('50.00');
        DB::table('agency_limits')->insert(['agency_id' => $this->agency->id, 'max_daily_transfer' => 10]);
        $this->as($this->admin)->bc('fund', ['advertiserId' => '7001', 'requestId' => $r->id])->assertStatus(409)->assertJsonPath('code', 'daily_limit');
        $this->assertSame('pending', $r->fresh()->status); // can be retried or declined
        $this->assertSame(0, $this->transfers());
    }

    public function test_disconnect_and_reads(): void
    {
        $this->as($this->admin)->getJson('/api/tiktok-bc/connection?agencyId='.$this->agency->id)->assertOk()->assertJsonPath('max_transfer', '1000.00');
        $this->getJson('/api/tiktok-bc/transfers?agencyId='.$this->agency->id)->assertOk()->assertJsonCount(0);
        $this->bc('disconnect')->assertOk();
        $this->assertSame(0, BcConnection::count());
        $this->bc('balances')->assertStatus(400)->assertJsonPath('code', 'not_connected');
        $this->bc('set-bc', ['bcId' => 'abc'])->assertStatus(400);
    }

    public function test_set_bc(): void
    {
        $this->as($this->admin)->bc('set-bc', ['bcId' => ' 1234567 ', 'bcName' => 'Mine'])->assertOk();
        $this->assertSame(['1234567', 'Mine'], [BcConnection::first()->bc_id, BcConnection::first()->bc_name]);
    }
}
