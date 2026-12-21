<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Core\AgencyLinks;
use App\Modules\Core\Events\AgencyInviteAccepted;
use App\Modules\Money\Models\BcConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CoreAgencyLinksTest extends TestCase
{
    use CoreWorld, RefreshDatabase;

    private User $userOwner;

    private string $sealed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
        // $this->agency manages TikTok accounts; $this->other's owner is the "ad-account owner" who joins.
        BcConnection::create(['agency_id' => $this->agency->id, 'access_token' => 'agency-token']);
        $this->sealed = DB::table('bc_connections')->value('access_token'); // the encrypted value agency-join copies
        foreach (['adv1' => 'Shop One', 'adv2' => 'Shop Two', 'adv3' => 'Shop Three'] as $id => $name) {
            DB::table('bc_accounts')->insert(['agency_id' => $this->agency->id, 'bc_id' => 'bc1', 'bc_name' => 'BC', 'advertiser_id' => $id, 'advertiser_name' => $name]);
        }
        $this->userOwner = $this->otherOwner;
    }

    private function links(array $body, ?User $as = null)
    {
        return $this->as($as ?? $this->owner)->postJson('/api/agency-links', $body + ['agencyId' => $this->agency->id]);
    }

    /** Invites adv1 and returns the one-time token from the link. */
    private function token(string $adv = 'adv1'): string
    {
        $url = $this->links(['action' => 'invite', 'advertiserIds' => [$adv]])->assertOk()->json('links.0.url');

        return explode('token=', $url)[1];
    }

    private function join(array $body, ?User $as = null)
    {
        return $this->as($as ?? $this->userOwner)->postJson('/api/agency-join', $body + ['clientId' => $this->otherClient->id]);
    }

    public function test_list_shows_each_accounts_status(): void
    {
        $r = $this->links(['action' => 'list'])->assertOk();
        $this->assertSame(3, $r->json('counts.total'));
        $this->assertSame(3, $r->json('counts.notInvited'));
        $this->token('adv1');
        $this->links(['action' => 'list'])->assertJsonPath('counts.invited', 1)->assertJsonPath('accounts.0.status', 'invited');
    }

    public function test_build_list_statuses_expiry_and_ended_links(): void
    {
        $acc = fn ($id) => (object) ['advertiser_id' => $id, 'advertiser_name' => null, 'bc_id' => 'b', 'bc_name' => null];
        $now = strtotime('2026-12-14 12:00:00');
        $out = AgencyLinks::buildList(
            [$acc('a'), $acc('b'), $acc('c'), $acc('d')],
            [(object) ['id' => 'i1', 'advertiser_id' => 'a', 'created_at' => 'x', 'expires_at' => '2026-12-20 00:00:00'], (object) ['id' => 'i2', 'advertiser_id' => 'b', 'created_at' => 'x', 'expires_at' => '2026-12-01 00:00:00']],
            [(object) ['id' => 'l1', 'advertiser_id' => 'c', 'status' => 'active', 'linked_at' => 'y'], (object) ['id' => 'l2', 'advertiser_id' => 'd', 'status' => 'revoked', 'linked_at' => 'y']],
            $now,
        );
        $this->assertSame(['invited', 'not_invited', 'joined', 'revoked'], array_column($out['accounts'], 'status'));
        $this->assertSame(['total' => 4, 'notInvited' => 2, 'invited' => 1, 'joined' => 1], $out['counts']);
        $this->assertSame('a', $out['accounts'][0]['name']);
    }

    public function test_only_owners_and_admins_with_ad_accounts_manage_links(): void
    {
        $this->links(['action' => 'list'], $this->adminAll)->assertOk();
        foreach ([$this->admin, $this->viewer, $this->clientUser, $this->userOwner] as $u) {
            $this->links(['action' => 'list'], $u)->assertForbidden();
        }
        $this->links(['action' => 'invite', 'advertiserIds' => ['adv1']], $this->admin)->assertForbidden();
        $this->assertSame(0, DB::table('ad_account_invites')->count());
        $this->as($this->owner)->postJson('/api/agency-links', ['action' => 'list'])->assertStatus(400);
    }

    public function test_invite_stores_only_the_hash_and_replaces_the_open_invite(): void
    {
        $r = $this->links(['action' => 'invite', 'advertiserIds' => ['adv1', 'adv1', 'adv2'], 'note' => '  hi  '])->assertOk();
        $this->assertCount(2, $r->json('links'));
        $token = explode('token=', $r->json('links.0.url'))[1];
        $this->assertStringStartsWith('https://app.test/join?token=', $r->json('links.0.url'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $this->assertDatabaseHas('ad_account_invites', ['advertiser_id' => 'adv1', 'token_hash' => hash('sha256', $token), 'note' => 'hi']);
        $this->assertDatabaseMissing('ad_account_invites', ['token_hash' => $token]);

        $this->links(['action' => 'invite', 'advertiserIds' => ['adv1']])->assertOk();
        $this->assertSame(1, DB::table('ad_account_invites')->where('advertiser_id', 'adv1')->whereNull('revoked_at')->count());
        $this->assertSame(1, DB::table('ad_account_invites')->where('advertiser_id', 'adv1')->whereNotNull('revoked_at')->count());
        // the replaced token no longer previews
        $this->postJson('/api/agency-join/preview', ['token' => $token])->assertJson(['valid' => false]);
    }

    public function test_invite_validation(): void
    {
        $this->links(['action' => 'invite', 'advertiserIds' => []])->assertStatus(400);
        $this->links(['action' => 'invite', 'advertiserIds' => [1]])->assertStatus(400);
        $this->links(['action' => 'invite', 'advertiserIds' => array_map(fn ($i) => "a$i", range(1, 51))])->assertStatus(400);
        $this->links(['action' => 'invite', 'advertiserIds' => ['not-mine']])->assertStatus(400);
        $this->links(['action' => 'what'])->assertStatus(400);
        $this->assertSame(0, DB::table('ad_account_invites')->count());
    }

    public function test_revoke_invite(): void
    {
        $token = $this->token();
        $id = DB::table('ad_account_invites')->value('id');
        $this->links(['action' => 'revoke-invite', 'inviteId' => $id], $this->userOwner)->assertForbidden();
        $this->links(['action' => 'revoke-invite', 'inviteId' => $id])->assertOk();
        $this->links(['action' => 'revoke-invite', 'inviteId' => $id])->assertStatus(404);
        $this->join(['action' => 'accept', 'token' => $token])->assertStatus(400)->assertJsonPath('code', 'invite_invalid');
    }

    public function test_preview_is_public_and_gives_nothing_away(): void
    {
        $token = $this->token();
        $this->postJson('/api/agency-join/preview', ['token' => $token])->assertOk()->assertExactJson(['valid' => true, 'agencyName' => 'Acme', 'advertiserName' => 'Shop One']);
        foreach ([str_repeat('0', 64), 'short', null, strtoupper($token)] as $bad) {
            $this->postJson('/api/agency-join/preview', ['token' => $bad])->assertExactJson(['valid' => false]);
        }
        DB::table('ad_account_invites')->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/agency-join/preview', ['token' => $token])->assertExactJson(['valid' => false]);
    }

    public function test_accept_links_the_account_and_copies_the_agency_login(): void
    {
        Event::fake([AgencyInviteAccepted::class]);
        $token = $this->token();
        $this->join(['action' => 'accept', 'token' => $token])->assertOk()->assertJson(['success' => true, 'agencyName' => 'Acme', 'advertiserName' => 'Shop One']);

        $this->assertDatabaseHas('agency_client_links', ['agency_id' => $this->agency->id, 'client_id' => $this->otherClient->id, 'advertiser_id' => 'adv1', 'status' => 'active', 'agency_name' => 'Acme', 'can_run_ads' => true]);
        $this->assertDatabaseHas('tiktok_accounts', ['client_id' => $this->otherClient->id, 'advertiser_id' => 'adv1', 'access_token' => $this->sealed, 'managed_by_agency_id' => $this->agency->id]);
        $this->assertNotNull(DB::table('ad_account_invites')->value('accepted_at'));
        Event::assertDispatched(AgencyInviteAccepted::class, fn ($e) => $e->clientId === $this->otherClient->id && $e->advertiserId === 'adv1');

        // a used token is dead, and the agency list now says joined
        $this->join(['action' => 'accept', 'token' => $token])->assertStatus(400)->assertJsonPath('code', 'invite_invalid');
        $this->links(['action' => 'list'])->assertJsonPath('counts.joined', 1);
        $this->links(['action' => 'invite', 'advertiserIds' => ['adv1']])->assertStatus(400); // already joined
    }

    public function test_accept_rules(): void
    {
        $token = $this->token();
        $this->join(['action' => 'accept', 'token' => 'nope'])->assertStatus(400)->assertJsonPath('code', 'invite_invalid');
        // the agency's own workspace cannot join its own invite
        $this->join(['action' => 'accept', 'token' => $token, 'clientId' => $this->client->id], $this->owner)->assertStatus(400)->assertJsonPath('code', 'own_agency');
        // somebody else's client, or a login that is not owner/admin of the workspace
        $this->join(['action' => 'accept', 'token' => $token, 'clientId' => $this->client->id], $this->userOwner)->assertForbidden();
        $viewer = $this->member($this->other, 'viewer');
        $this->join(['action' => 'accept', 'token' => $token], $viewer)->assertForbidden()->assertJsonPath('error', 'Only workspace owners and admins can do this');
        $this->join(['action' => 'accept', 'token' => $token, 'clientId' => null], $this->userOwner)->assertStatus(400);
        $admin = $this->member($this->other, 'admin');
        $this->join(['action' => 'accept', 'token' => $token], $admin)->assertOk();
        $this->assertSame(0, DB::table('agency_client_links')->where('status', 'revoked')->count());
    }

    public function test_an_ad_account_has_one_managing_agency(): void
    {
        $token = $this->token();
        // a third workspace already holds adv1 through a link
        $third = $this->member(\App\Models\Agency::create(['name' => 'Third']), 'owner');
        $thirdClient = \App\Models\Client::create(['agency_id' => \App\Models\Agency::where('name', 'Third')->value('id'), 'name' => 'T']);
        DB::table('agency_client_links')->insert(['id' => (string) Str::uuid(), 'agency_id' => $this->other->id, 'agency_name' => 'Other', 'client_id' => $this->otherClient->id, 'advertiser_id' => 'adv1']);
        $this->join(['action' => 'accept', 'token' => $token, 'clientId' => $thirdClient->id], $third)->assertStatus(409)->assertJsonPath('code', 'already_linked');
        // nothing half-done: invite still open, no login copy
        $this->assertNull(DB::table('ad_account_invites')->value('accepted_at'));
        $this->assertDatabaseMissing('tiktok_accounts', ['client_id' => $thirdClient->id]);
    }

    public function test_accepting_with_an_existing_login_for_that_account_just_swaps_the_token(): void
    {
        DB::table('tiktok_accounts')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->otherClient->id, 'advertiser_id' => 'adv1', 'access_token' => 'users-own']);
        $this->join(['action' => 'accept', 'token' => $this->token()])->assertOk();
        $this->assertSame(1, DB::table('tiktok_accounts')->where('client_id', $this->otherClient->id)->count());
        $this->assertDatabaseHas('tiktok_accounts', ['advertiser_id' => 'adv1', 'access_token' => $this->sealed, 'managed_by_agency_id' => $this->agency->id]);
    }

    public function test_plan_limit_from_the_database_maps_to_a_409(): void
    {
        $this->other->forceFill(['account_type' => 'individual'])->save();
        DB::table('tiktok_accounts')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->otherClient->id, 'advertiser_id' => 'already-here', 'access_token' => 'x']);
        $this->join(['action' => 'accept', 'token' => $this->token()])->assertStatus(409)->assertJsonPath('code', 'limit');
        $this->assertDatabaseMissing('agency_client_links', ['advertiser_id' => 'adv1']);
        $this->assertNull(DB::table('ad_account_invites')->value('accepted_at'));
    }

    public function test_leave_and_unlink_end_the_link_and_drop_the_agencys_login(): void
    {
        $this->join(['action' => 'accept', 'token' => $this->token('adv1')])->assertOk();
        $this->join(['action' => 'accept', 'token' => $this->token('adv2')])->assertOk();
        $one = DB::table('agency_client_links')->where('advertiser_id', 'adv1')->value('id');
        $two = DB::table('agency_client_links')->where('advertiser_id', 'adv2')->value('id');

        $this->join(['action' => 'leave', 'linkId' => $one], $this->viewer)->assertForbidden();
        $this->join(['action' => 'leave', 'linkId' => (string) Str::uuid()])->assertStatus(404);
        $this->join(['action' => 'leave', 'linkId' => $one])->assertOk();
        $this->join(['action' => 'leave', 'linkId' => $one])->assertStatus(409);
        $this->assertDatabaseHas('agency_client_links', ['id' => $one, 'status' => 'revoked', 'revoked_by' => 'user']);
        $this->assertDatabaseMissing('tiktok_accounts', ['advertiser_id' => 'adv1']);
        $this->assertDatabaseHas('tiktok_accounts', ['advertiser_id' => 'adv2']);

        // the agency can only end its own links
        $this->links(['action' => 'unlink', 'linkId' => $two], $this->userOwner)->assertForbidden();
        $this->links(['action' => 'unlink', 'linkId' => (string) Str::uuid()])->assertStatus(404);
        $this->links(['action' => 'unlink', 'linkId' => $two])->assertOk();
        $this->links(['action' => 'unlink', 'linkId' => $two])->assertStatus(409);
        $this->assertDatabaseHas('agency_client_links', ['id' => $two, 'status' => 'revoked', 'revoked_by' => 'agency']);
        $this->assertDatabaseMissing('tiktok_accounts', ['advertiser_id' => 'adv2']);
        // revoked accounts can be invited again
        $this->links(['action' => 'list'])->assertJsonPath('counts.notInvited', 3);
        $this->token('adv1');
    }

    public function test_leave_cannot_touch_another_clients_link(): void
    {
        $this->join(['action' => 'accept', 'token' => $this->token()])->assertOk();
        $link = DB::table('agency_client_links')->value('id');
        $third = $this->member(\App\Models\Agency::create(['name' => 'Third']), 'owner');
        $thirdClient = \App\Models\Client::create(['agency_id' => \App\Models\Agency::where('name', 'Third')->value('id'), 'name' => 'T']);
        $this->join(['action' => 'leave', 'linkId' => $link, 'clientId' => $thirdClient->id], $third)->assertStatus(404);
        $this->assertDatabaseHas('agency_client_links', ['id' => $link, 'status' => 'active']);
    }

    public function test_run_ads_switch_belongs_to_the_user(): void
    {
        $this->join(['action' => 'accept', 'token' => $this->token()])->assertOk();
        $url = "/api/clients/{$this->otherClient->id}/link-run-ads";
        $this->as($this->owner)->postJson($url, ['allow' => false])->assertForbidden(); // the managing agency cannot switch it
        $this->as($this->userOwner)->postJson($url, ['allow' => 'maybe'])->assertStatus(422);
        $this->postJson($url, ['allow' => false])->assertOk();
        $this->assertDatabaseHas('agency_client_links', ['advertiser_id' => 'adv1', 'can_run_ads' => false]);
    }

    public function test_linked_accounts_report_is_staff_only(): void
    {
        $this->as($this->viewer)->getJson("/api/agencies/{$this->agency->id}/linked-accounts")->assertOk();
        $this->as($this->clientUser)->getJson("/api/agencies/{$this->agency->id}/linked-accounts")->assertForbidden();
        $this->as($this->userOwner)->getJson("/api/agencies/{$this->agency->id}/linked-accounts")->assertForbidden();
        $this->as($this->userOwner)->getJson("/api/agencies/{$this->agency->id}/linked-accounts/{$this->otherClient->id}/campaigns")->assertForbidden();
        if (! Schema::hasColumn('leads', 'stage')) {
            $this->markTestSkipped('leads has no stage column here');
        }
        $this->join(['action' => 'accept', 'token' => $this->token()])->assertOk();
        $r = $this->as($this->viewer)->getJson("/api/agencies/{$this->agency->id}/linked-accounts")->assertOk();
        $this->assertSame([$this->otherClient->id], array_column($r->json(), 'client_id'));
        $this->assertEquals(0, $r->json('0.spend'));
        $this->getJson("/api/agencies/{$this->agency->id}/linked-accounts/{$this->otherClient->id}/campaigns")->assertOk();
    }

    private function fakeTikTok(int $bcCode = 0): void
    {
        $t = 'https://business-api.tiktok.com/open_api/v1.3';
        Http::fake([
            "$t/bc/get/*" => Http::response($bcCode ? ['code' => $bcCode, 'message' => 'bad token'] : ['code' => 0, 'data' => ['list' => [
                ['bc_info' => ['bc_id' => 'bc9', 'name' => 'Nine'], 'user_role' => 'ADMIN', 'ext_user_role' => ['finance_role' => 'MANAGER']]]]]),
            "$t/advertiser/balance/get/*" => Http::response(['code' => 0, 'data' => ['advertiser_account_list' => [
                ['advertiser_id' => 'new1', 'advertiser_name' => 'Fresh', 'account_balance' => 5, 'currency' => 'USD']], 'page_info' => ['total_page' => 1]]]),
            "$t/bc/balance/get/*" => Http::response(['code' => 0, 'data' => ['valid_account_balance' => 10, 'currency' => 'USD']]),
        ]);
    }

    public function test_refresh_reads_the_business_centers_and_remembers_the_accounts(): void
    {
        $this->fakeTikTok();
        $this->links(['action' => 'refresh'])->assertOk()->assertJson(['accounts' => 1]);
        $this->assertDatabaseHas('bc_accounts', ['agency_id' => $this->agency->id, 'advertiser_id' => 'new1', 'bc_id' => 'bc9']);
        $this->links(['action' => 'refresh'], $this->admin)->assertForbidden(); // needs ad_accounts
    }

    public function test_refresh_errors(): void
    {
        $this->fakeTikTok(40100);
        $this->links(['action' => 'refresh'])->assertStatus(502)->assertJsonPath('code', 'tiktok_error');
        DB::table('bc_connections')->where('agency_id', $this->agency->id)->update(['selected_bc_ids' => '[]']);
        $this->links(['action' => 'refresh'])->assertStatus(409)->assertJsonPath('code', 'choose_bc');
        DB::table('bc_connections')->delete();
        $this->links(['action' => 'refresh'])->assertStatus(400)->assertJsonPath('code', 'not_connected');
    }

    public function test_disconnecting_the_business_center_ends_every_link_and_the_users_login_copies(): void
    {
        $this->join(['action' => 'accept', 'token' => $this->token('adv1')])->assertOk();
        $this->join(['action' => 'accept', 'token' => $this->token('adv2')])->assertOk();
        $this->as($this->owner)->postJson('/api/tiktok-bc/disconnect', ['agencyId' => $this->agency->id])->assertOk();
        $this->assertSame(0, DB::table('agency_client_links')->where('status', 'active')->count());
        $this->assertSame(2, DB::table('agency_client_links')->where('revoked_by', 'agency')->count());
        $this->assertSame(0, DB::table('tiktok_accounts')->where('managed_by_agency_id', $this->agency->id)->count());
        $this->assertSame(0, DB::table('bc_connections')->count());
    }
}
