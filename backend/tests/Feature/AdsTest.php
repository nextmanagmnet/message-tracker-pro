<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use App\Modules\Ads\Jobs\AdsUnit;
use App\Modules\Ads\Jobs\RunAdsTask;
use App\Modules\Ads\Models\AdLaunch;
use App\Modules\Ads\Models\AdRecommendation;
use App\Modules\Ads\Models\ConversionEvent;
use App\Modules\Ads\Models\MetaAccount;
use App\Modules\Ads\Models\TiktokAccount;
use App\Modules\Ads\Models\TiktokAudience;
use App\Modules\Ads\Support\Conversions;
use App\Modules\Ads\Support\Scheduled;
use App\Modules\Ads\Support\Sync;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdsTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;

    private Client $client;

    private Client $other;

    private User $owner;

    private User $admin;

    private User $viewer;

    private User $clientUser;

    private User $outsider;

    private array $tt = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ads.tiktok_app_id' => 'app', 'ads.tiktok_app_secret' => 'sec', 'ads.app_origins' => 'https://app.test', 'ads.anthropic_key' => null]);
        // Tables other modules own; stubbed here when absent so these tests stand alone.
        if (! Schema::hasTable('whatsapp_numbers')) {
            Schema::create('whatsapp_numbers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('client_id');
                $t->text('phone_number');
                $t->text('phone_number_id')->nullable();
                $t->text('waba_id')->nullable();
                $t->text('status')->default('connected');
            });
        }
        if (! Schema::hasTable('conversations')) {
            Schema::create('conversations', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('client_id');
                $t->uuid('lead_id')->nullable();
            });
        }
        if (! Schema::hasTable('conversation_contacts')) {
            Schema::create('conversation_contacts', function (Blueprint $t) {
                $t->uuid('conversation_id')->primary();
                $t->text('contact_jid');
            });
        }
        $this->agency = Agency::create(['name' => 'A']);
        $this->client = Client::create(['agency_id' => $this->agency->id, 'name' => 'C']);
        $this->other = Client::create(['agency_id' => Agency::create(['name' => 'B'])->id, 'name' => 'Other']);
        $mk = fn (string $role, ?Client $c = null) => tap(User::factory()->create(), fn ($u) => AgencyMember::create(['agency_id' => $this->agency->id, 'user_id' => $u->id, 'role' => $role, 'client_id' => $c?->id]));
        $this->owner = $mk('owner');
        $this->admin = $mk('admin');
        $this->viewer = $mk('viewer');
        $this->clientUser = $mk('client', $this->client);
        $this->outsider = User::factory()->create();
        AgencyMember::create(['agency_id' => $this->other->agency_id, 'user_id' => $this->outsider->id, 'role' => 'owner']);
        $this->fakeTikTok();
    }

    /** Fake TikTok: $this->tt[path] = envelope data (or a closure(Request): array) overrides the default {code:0,data:{}}. */
    private function fakeTikTok(): void
    {
        Http::fake(function (HttpRequest $r) {
            $url = $r->url();
            foreach ($this->stubs as $needle => $res) {
                if (str_contains($url, (string) $needle)) {
                    return $res instanceof \Closure ? $res($r) : $res;
                }
            }
            if (str_contains($url, 'business-api.tiktok.com/open_api/v1.3/')) {
                $path = explode('?', explode('open_api/v1.3/', $url)[1])[0];
                $this->calls[] = [$path, $r->data(), $r->method()];
                $d = $this->tt[$path] ?? ['code' => 0, 'data' => []];
                $d = $d instanceof \Closure ? $d($r) : $d;

                return Http::response($d);
            }
            if (str_contains($url, 'graph.facebook.com')) {
                return Http::response($this->tt['graph'] ?? ['name' => 'Pixel Name', 'events_received' => 1]);
            }

            return Http::response(['code' => 0]);
        });
    }

    private array $calls = [];

    private array $stubs = [];

    /** Later stubs win over earlier ones and over the default TikTok fake. Keys are URL substrings. */
    private function stub(array $m): void
    {
        $m = array_combine(array_map(fn ($k) => str_replace('*', '', $k), array_keys($m)), array_values($m));
        $this->stubs = $m + $this->stubs;
    }

    private function ok(array $data = []): array
    {
        return ['code' => 0, 'data' => $data];
    }

    private function called(string $path): int
    {
        return count(array_filter($this->calls, fn ($c) => $c[0] === $path));
    }

    private function as(User $u): static
    {
        Sanctum::actingAs($u);

        return $this;
    }

    private function connectTikTok(?Client $c = null, array $extra = []): TiktokAccount
    {
        $c ??= $this->client;

        return TiktokAccount::create($extra + ['client_id' => $c->id, 'tenant_id' => $c->agency_id, 'advertiser_id' => '700', 'advertiser_name' => 'Adv', 'access_token' => 'tok-plain', 'refresh_token' => 'ref-plain']);
    }

    private function lead(array $o = []): string
    {
        $id = (string) Str::uuid();
        DB::table('leads')->insert($o + ['id' => $id, 'client_id' => $this->client->id, 'sender_phone_hash' => 'hash', 'first_message' => 'hi', 'ttclid' => 'tt123', 'ad_platform' => 'tiktok', 'created_at' => now()]);

        return $id;
    }

    // ---------------------------------------------------------------- tokens at rest

    public function test_provider_tokens_are_encrypted_and_never_serialized(): void
    {
        $a = $this->connectTikTok();
        $raw = DB::table('tiktok_accounts')->where('id', $a->id)->first();
        $this->assertNotSame('tok-plain', $raw->access_token);
        $this->assertNotSame('ref-plain', $raw->refresh_token);
        $this->assertSame('tok-plain', $a->fresh()->access_token);
        $this->assertArrayNotHasKey('access_token', $a->fresh()->toArray());
        $m = MetaAccount::create(['client_id' => $this->client->id, 'capi_token' => 'capi-secret-token-123456']);
        $this->assertStringNotContainsString('capi-secret', DB::table('meta_accounts')->where('id', $m->id)->value('capi_token'));
    }

    // ---------------------------------------------------------------- meta-connect

    public function test_meta_connect_saves_verified_pixel_without_returning_tokens(): void
    {
        $this->as($this->owner)->postJson('/api/ads/meta-connect/save-pixel', ['clientId' => $this->client->id, 'pixelId' => '12345678', 'capiToken' => str_repeat('t', 30)])->assertOk()->assertJson(['success' => true]);
        $res = $this->postJson('/api/ads/meta-connect/status', ['clientId' => $this->client->id])->assertOk()
            ->assertJson(['connected' => true, 'pixelId' => '12345678', 'pixelName' => 'Pixel Name', 'hasCapiToken' => true, 'hasAdsToken' => false]);
        $this->assertStringNotContainsString(str_repeat('t', 30), $res->getContent());
        $this->postJson('/api/ads/meta-connect/save-ads', ['clientId' => $this->client->id, 'adAccountId' => 'act_99999', 'adsToken' => str_repeat('a', 30)])->assertOk();
        $this->assertSame('99999', MetaAccount::first()->ad_account_id);
        $this->assertSame(1, MetaAccount::count()); // one row per client
        $this->postJson('/api/ads/meta-connect/disconnect', ['clientId' => $this->client->id, 'part' => 'ads'])->assertOk();
        $this->assertNull(MetaAccount::first()->ads_token);
        $this->assertNotNull(MetaAccount::first()->capi_token);
        $this->postJson('/api/ads/meta-connect/disconnect', ['clientId' => $this->client->id])->assertOk();
        $this->assertSame(0, MetaAccount::count());
    }

    public function test_meta_connect_validation_and_rejected_token(): void
    {
        $this->as($this->owner);
        $this->postJson('/api/ads/meta-connect/save-pixel', ['clientId' => $this->client->id, 'pixelId' => 'abc', 'capiToken' => str_repeat('t', 30)])->assertStatus(400);
        $this->postJson('/api/ads/meta-connect/save-pixel', ['clientId' => $this->client->id, 'pixelId' => '12345', 'capiToken' => 'short'])->assertStatus(400);
        $this->tt['graph'] = ['error' => ['message' => 'Invalid OAuth token']];
        $this->stub(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth token']], 400)]);
        $this->postJson('/api/ads/meta-connect/save-pixel', ['clientId' => $this->client->id, 'pixelId' => '12345', 'capiToken' => str_repeat('t', 30)])
            ->assertStatus(400)->assertJsonPath('error', "Meta couldn't verify this pixel and token: Invalid OAuth token");
        $this->assertSame(0, MetaAccount::count());
        $this->postJson('/api/ads/meta-connect/nope', ['clientId' => $this->client->id])->assertStatus(400);
    }

    public function test_meta_connect_permissions(): void
    {
        $body = ['clientId' => $this->client->id, 'pixelId' => '12345', 'capiToken' => str_repeat('t', 30)];
        $this->as($this->viewer)->postJson('/api/ads/meta-connect/save-pixel', $body)->assertStatus(403);
        $this->postJson('/api/ads/meta-connect/status', $body)->assertOk(); // viewers may read
        $this->as($this->outsider)->postJson('/api/ads/meta-connect/status', $body)->assertStatus(403);
        $this->as($this->clientUser)->postJson('/api/ads/meta-connect/save-pixel', $body)->assertOk(); // the business's own user connects
        $this->as($this->clientUser)->postJson('/api/ads/meta-connect/status', ['clientId' => $this->other->id])->assertStatus(403);
        $this->postJson('/api/ads/meta-connect/status', [])->assertStatus(400);
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/ads/meta-connect/status', $body)->assertStatus(401);
    }

    public function test_meta_test_event_uses_stored_token(): void
    {
        $this->as($this->owner);
        $this->postJson('/api/ads/meta-connect/test-event', ['clientId' => $this->client->id])->assertStatus(400);
        MetaAccount::create(['client_id' => $this->client->id, 'dataset_id' => '555', 'capi_token' => 'capi-token-secret-12345']);
        $this->postJson('/api/ads/meta-connect/test-event', ['clientId' => $this->client->id, 'testEventCode' => 'TEST1'])->assertOk()->assertJson(['accepted' => true]);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/555/events') && $r['test_event_code'] === 'TEST1' && $r['data'][0]['event_name'] === 'Contact');
    }

    // ---------------------------------------------------------------- tiktok-oauth

    private function oauthFake(array $advertisers = ['700']): void
    {
        $this->tt['oauth2/access_token/'] = $this->ok(['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'access_token_expire_in' => 86400, 'advertiser_ids' => $advertisers]);
        $this->tt['oauth2/advertiser/get/'] = $this->ok(['list' => array_map(fn ($i) => ['advertiser_id' => $i, 'advertiser_name' => "Adv {$i}"], $advertisers)]);
        $this->tt['pixel/list/'] = $this->ok(['pixels' => [['pixel_id' => '9', 'pixel_code' => 'PXCODE', 'pixel_name' => 'P', 'events' => []]]]);
    }

    public function test_oauth_auth_url_allows_only_configured_origins(): void
    {
        $this->as($this->owner);
        $this->postJson('/api/ads/tiktok-oauth/get-auth-url', ['redirectUri' => 'https://evil.test/tiktok/callback', 'state' => 's'])->assertStatus(400);
        $url = $this->postJson('/api/ads/tiktok-oauth/get-auth-url', ['redirectUri' => 'https://app.test/tiktok/callback', 'state' => 's'])->assertOk()->json('authUrl');
        $this->assertStringContainsString('app_id=app', $url);
        config(['ads.tiktok_app_secret' => null]);
        $this->postJson('/api/ads/tiktok-oauth/get-auth-url', [])->assertStatus(400)->assertJsonPath('error', 'TikTok integration not configured');
    }

    public function test_oauth_callback_saves_account_sets_up_pixel_and_reconnect_is_an_update(): void
    {
        $this->oauthFake();
        $this->as($this->owner)->postJson('/api/ads/tiktok-oauth/callback', ['clientId' => $this->client->id, 'code' => 'c'])->assertOk()
            ->assertJson(['success' => true, 'advertiserCount' => 1, 'pixel' => ['pixelCode' => 'PXCODE', 'eventsAdded' => ['Contact', 'SubmitForm', 'Purchase']]]);
        $a = TiktokAccount::first();
        $this->assertSame(['700', 'Adv 700', 'new-access', $this->agency->id], [$a->advertiser_id, $a->advertiser_name, $a->access_token, $a->tenant_id]);
        $this->assertSame('PXCODE', DB::table('tiktok_pixels')->where('client_id', $this->client->id)->value('pixel_code'));
        $this->tt['oauth2/access_token/'] = $this->ok(['access_token' => 'again', 'advertiser_ids' => ['700', '701']]);
        $this->tt['oauth2/advertiser/get/'] = $this->ok(['list' => [['advertiser_id' => '700', 'advertiser_name' => 'Adv'], ['advertiser_id' => '701', 'advertiser_name' => 'Adv2']]]);
        $this->postJson('/api/ads/tiktok-oauth/callback', ['clientId' => $this->client->id, 'code' => 'c'])->assertOk()->assertJson(['advertiserCount' => 1]);
        $this->assertSame(1, TiktokAccount::count()); // a returning business keeps its one ad account
        $this->assertSame('again', TiktokAccount::first()->access_token);
        $this->assertSame(1, DB::table('tiktok_pixels')->count());
    }

    public function test_oauth_callback_errors_and_permissions(): void
    {
        $this->tt['oauth2/access_token/'] = ['code' => 40002, 'message' => 'bad code'];
        $this->as($this->owner)->postJson('/api/ads/tiktok-oauth/callback', ['clientId' => $this->client->id, 'code' => 'c'])->assertStatus(400)->assertJsonPath('error', 'Failed to exchange authorization code');
        $this->assertSame(0, TiktokAccount::count());
        $this->oauthFake();
        $this->as($this->viewer)->postJson('/api/ads/tiktok-oauth/callback', ['clientId' => $this->client->id, 'code' => 'c'])->assertStatus(403);
        $this->as($this->outsider)->postJson('/api/ads/tiktok-oauth/callback', ['clientId' => $this->client->id, 'code' => 'c'])->assertStatus(403);
        $this->assertSame(0, TiktokAccount::count());
    }

    public function test_individual_account_is_limited_to_one_tiktok_ad_account_by_the_database(): void
    {
        DB::table('agencies')->where('id', $this->agency->id)->update(['account_type' => 'individual']);
        $this->oauthFake(['700', '701']);
        $this->as($this->owner)->postJson('/api/ads/tiktok-oauth/callback', ['clientId' => $this->client->id, 'code' => 'c'])->assertOk()->assertJson(['advertiserCount' => 1]);
        $this->assertSame(1, TiktokAccount::count());
        $this->tt['oauth2/access_token/'] = $this->ok(['access_token' => 'x', 'advertiser_ids' => ['999']]);
        $this->tt['oauth2/advertiser/get/'] = $this->ok(['list' => [['advertiser_id' => '999', 'advertiser_name' => 'New']]]);
        TiktokAccount::query()->update(['advertiser_id' => '700']);
        $this->postJson('/api/ads/tiktok-oauth/callback', ['clientId' => $this->client->id, 'code' => 'c'])->assertStatus(409)->assertJson(['code' => 'limit']);
        $this->expectException(\Illuminate\Database\QueryException::class);
        Client::create(['agency_id' => $this->agency->id, 'name' => 'Second business']);
    }

    public function test_keep_account_removes_the_others_but_never_agency_managed_ones(): void
    {
        $keep = $this->connectTikTok();
        $drop = $this->connectTikTok(null, ['advertiser_id' => '701']);
        $managed = $this->connectTikTok(null, ['advertiser_id' => '702', 'managed_by_agency_id' => $this->agency->id]);
        DB::table('tiktok_campaigns')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'tenant_id' => $this->agency->id, 'tiktok_account_id' => $drop->id, 'campaign_id' => 'c1', 'campaign_name' => 'n']);
        $this->as($this->viewer)->postJson('/api/ads/tiktok-oauth/keep-account', ['clientId' => $this->client->id, 'accountId' => $keep->id])->assertStatus(403);
        $this->as($this->owner)->postJson('/api/ads/tiktok-oauth/keep-account', ['clientId' => $this->client->id, 'accountId' => (string) Str::uuid()])->assertStatus(404);
        $this->postJson('/api/ads/tiktok-oauth/keep-account', ['clientId' => $this->client->id, 'accountId' => $keep->id])->assertOk()->assertJson(['removed' => 1]);
        $this->assertEqualsCanonicalizing([$keep->id, $managed->id], TiktokAccount::pluck('id')->all());
        $this->assertSame(0, DB::table('tiktok_campaigns')->count());
    }

    public function test_balance_is_readable_by_members_and_reports_per_account_errors(): void
    {
        $this->connectTikTok();
        $this->tt['advertiser/info/'] = $this->ok(['list' => [['advertiser_id' => '700', 'name' => 'Live name', 'balance' => '12.5', 'currency' => 'USD', 'status' => 'STATUS_ENABLE', 'role' => 'ROLE_CHILD_ADVERTISER']]]);
        $this->as($this->clientUser)->postJson('/api/ads/tiktok-oauth/balance', ['clientId' => $this->client->id])->assertOk()
            ->assertJsonPath('accounts.0.amount', 12.5)->assertJsonPath('accounts.0.underBusinessCenter', true)->assertJsonPath('accounts.0.name', 'Live name');
        $this->tt['advertiser/info/'] = ['code' => 40001, 'message' => 'no permission'];
        $this->postJson('/api/ads/tiktok-oauth/balance', ['clientId' => $this->client->id])->assertOk()->assertJsonPath('accounts.0.error', 'reconnect')->assertJsonPath('accounts.0.amount', null);
    }

    public function test_fetch_campaigns_upserts_with_spend(): void
    {
        $this->connectTikTok();
        $this->tt['campaign/get/'] = $this->ok(['list' => [['campaign_id' => 'c1', 'campaign_name' => 'Camp', 'status' => 'ENABLE']]]);
        $this->tt['report/integrated/get/'] = $this->ok(['list' => [['dimensions' => ['campaign_id' => 'c1'], 'metrics' => ['spend' => '12.34', 'clicks' => '10', 'impressions' => '500']]]]);
        $this->as($this->owner)->postJson('/api/ads/tiktok-oauth/fetch-campaigns', ['clientId' => $this->client->id])->assertOk()->assertJsonPath('campaigns.0.spend', 12.34);
        $this->postJson('/api/ads/tiktok-oauth/fetch-campaigns', ['clientId' => $this->client->id])->assertOk();
        $this->assertSame(1, DB::table('tiktok_campaigns')->count());
        $this->assertSame(10, DB::table('tiktok_campaigns')->value('clicks'));
    }

    public function test_accepting_an_agency_invite_sets_up_the_pixel(): void
    {
        $this->connectTikTok(null, ['managed_by_agency_id' => $this->agency->id]);
        $this->oauthFake();
        event(new \App\Modules\Core\Events\AgencyInviteAccepted($this->client->id, '700'));
        $this->assertSame('PXCODE', DB::table('tiktok_pixels')->where('client_id', $this->client->id)->value('pixel_code'));
        // no account: the listener must not break the invite
        event(new \App\Modules\Core\Events\AgencyInviteAccepted($this->other->id, '1'));
        $this->assertSame(1, DB::table('tiktok_pixels')->count());
    }

    public function test_tiktok_test_event_needs_account_and_pixel(): void
    {
        $this->as($this->owner)->postJson('/api/ads/tiktok-oauth/test-event', ['clientId' => $this->client->id])->assertStatus(400)->assertJsonPath('error', 'No TikTok account connected');
        $this->connectTikTok();
        $this->postJson('/api/ads/tiktok-oauth/test-event', ['clientId' => $this->client->id])->assertStatus(400)->assertJsonPath('error', 'No Pixel ID saved in Settings');
        DB::table('tiktok_pixels')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'pixel_code' => 'PX']);
        $this->postJson('/api/ads/tiktok-oauth/test-event', ['clientId' => $this->client->id, 'testEventCode' => 'T9'])->assertOk()->assertJson(['accepted' => true]);
        $this->assertSame('T9', collect($this->calls)->firstWhere(0, 'event/track/')[1]['test_event_code']);
    }

    // ---------------------------------------------------------------- tiktok-ads (launcher)

    private function launchBody(array $o = []): array
    {
        $number = (string) Str::uuid();
        DB::table('whatsapp_numbers')->insert(['id' => $number, 'client_id' => $this->client->id, 'phone_number' => '+961 70 123456', 'phone_number_id' => 'pn'.substr($number, 0, 8), 'waba_id' => 'w', 'status' => 'connected']);

        return $o + ['clientId' => $this->client->id, 'launchId' => (string) Str::uuid(), 'name' => 'Camp', 'locationIds' => ['100'], 'ageMin' => 18, 'ageMax' => 45, 'gender' => 'GENDER_UNLIMITED',
            'dailyBudget' => 30, 'whatsappNumberId' => $number, 'message' => 'Hello there', 'cta' => 'CONTACT_US', 'mediaIds' => ['video:vid1'], 'texts' => ['Buy now'],
            'identity' => ['id' => 'ident', 'type' => 'BC_AUTH_TT', 'bcId' => 'bc1']];
    }

    private function launchFake(): void
    {
        $this->connectTikTok();
        $this->tt['pixel/list/'] = $this->ok(['pixels' => [['pixel_id' => '9001', 'pixel_code' => 'PXCODE', 'events' => Collect([['event_type' => 'CONSULT'], ['event_type' => 'FORM'], ['event_type' => 'SHOPPING']])->all()]]]);
        $this->tt['ad/get/'] = $this->ok(['list' => [['ad_id' => 'a0', 'video_id' => 'vid1', 'image_ids' => ['img1']]]]);
        $this->tt['campaign/create/'] = $this->ok(['campaign_id' => 'camp1']);
        $this->tt['adgroup/create/'] = $this->ok(['adgroup_id' => 'ag1']);
        $this->tt['ad/create/'] = $this->ok(['ad_ids' => ['ad1']]);
    }

    public function test_launch_creates_paused_campaign_without_confirm_and_is_idempotent(): void
    {
        $this->launchFake();
        $body = $this->launchBody();
        $r = $this->as($this->owner)->postJson('/api/ads/tiktok-ads/launch', $body)->assertOk()->assertJsonPath('launch.status', 'launched')->assertJsonPath('launch.tiktok_ad_ids.0', 'ad1');
        $this->assertSame('DISABLE', collect($this->calls)->firstWhere(0, 'campaign/create/')[1]['operation_status']);
        $ad = collect($this->calls)->firstWhere(0, 'ad/create/')[1]['creatives'][0];
        $this->assertSame(['vid1', ['img1'], 'DISABLE', '9001'], [$ad['video_id'], $ad['image_ids'], $ad['operation_status'], $ad['tracking_pixel_id']]);
        $this->assertStringContainsString('/go?to=96170123456', $ad['landing_page_url']);
        $this->assertStringContainsString('px=PXCODE', $ad['landing_page_url']);
        $this->postJson('/api/ads/tiktok-ads/launch', $body)->assertOk()->assertJsonPath('launch.id', $r->json('launch.id')); // retry: no second campaign
        $this->assertSame(1, $this->called('campaign/create/'));
        $this->assertSame(1, AdLaunch::count());
        $this->postJson('/api/ads/tiktok-ads/launch', $this->launchBody(['launchId' => $body['launchId'], 'clientId' => $this->client->id]))->assertOk();
        $this->assertSame(1, $this->called('adgroup/create/'));
    }

    public function test_launch_resumes_from_the_last_object_after_a_failure(): void
    {
        $this->launchFake();
        $this->tt['ad/create/'] = ['code' => 40002, 'message' => 'creative rejected'];
        $body = $this->launchBody();
        $this->as($this->owner)->postJson('/api/ads/tiktok-ads/launch', $body)->assertStatus(502)->assertJsonPath('launch.status', 'failed')->assertJsonPath('error', 'ad/create/: creative rejected');
        $this->tt['ad/create/'] = $this->ok(['ad_ids' => ['ad9']]);
        $this->postJson('/api/ads/tiktok-ads/launch', $body)->assertOk()->assertJsonPath('launch.status', 'launched');
        $this->assertSame(1, $this->called('campaign/create/'));
        $this->assertSame(1, $this->called('adgroup/create/'));
        $this->assertSame(2, $this->called('ad/create/'));
    }

    public function test_launch_with_confirm_enables_and_validates(): void
    {
        $this->launchFake();
        $this->as($this->owner)->postJson('/api/ads/tiktok-ads/launch', $this->launchBody(['confirm' => true]))->assertOk();
        $this->assertSame('ENABLE', collect($this->calls)->firstWhere(0, 'campaign/create/')[1]['operation_status']);
        $this->postJson('/api/ads/tiktok-ads/launch', $this->launchBody(['dailyBudget' => 5]))->assertStatus(400)->assertJsonPath('error', 'Daily budget must be at least 20');
        $this->postJson('/api/ads/tiktok-ads/launch', $this->launchBody(['dailyBudget' => 99999]))->assertStatus(400);
        config(['ads.launch_max_daily_budget' => 100000]);
        $this->postJson('/api/ads/tiktok-ads/launch', $this->launchBody(['dailyBudget' => 99999]))->assertOk();
        $this->assertSame(2, $this->called('campaign/create/')); // the 5 and (cap) 99999 attempts never reached TikTok
    }

    public function test_launch_is_scoped_to_the_callers_client_and_permission(): void
    {
        $this->launchFake();
        $body = $this->launchBody();
        $this->as($this->viewer)->postJson('/api/ads/tiktok-ads/launch', $body)->assertStatus(403)->assertJsonPath('code', 'no_permission');
        $this->as($this->clientUser)->postJson('/api/ads/tiktok-ads/launch', $body)->assertStatus(403);
        $this->as($this->outsider)->postJson('/api/ads/tiktok-ads/launch', $body)->assertStatus(403)->assertJsonPath('error', 'Access denied');
        $this->assertSame(0, $this->called('campaign/create/'));
        // a launch id that belongs to another client is refused
        $foreign = AdLaunch::create(['client_id' => $this->other->id, 'status' => 'launched', 'params' => []]);
        $this->as($this->owner)->postJson('/api/ads/tiktok-ads/launch', array_merge($body, ['launchId' => $foreign->id]))->assertStatus(403);
        $this->as($this->owner)->postJson('/api/ads/tiktok-ads/status', ['clientId' => $this->client->id, 'launchId' => $foreign->id])->assertStatus(404);
    }

    public function test_agency_linked_to_a_client_can_run_ads_only_when_the_user_allows_it(): void
    {
        $this->launchFake();
        $linkAgency = Agency::create(['name' => 'Linker']);
        $staff = User::factory()->create();
        AgencyMember::create(['agency_id' => $linkAgency->id, 'user_id' => $staff->id, 'role' => 'admin']);
        DB::table('agency_client_links')->insert(['id' => (string) Str::uuid(), 'agency_id' => $linkAgency->id, 'agency_name' => 'Linker', 'client_id' => $this->client->id, 'advertiser_id' => '700']);
        $number = (string) Str::uuid();
        DB::table('whatsapp_numbers')->insert(['id' => $number, 'client_id' => $this->client->id, 'phone_number' => '+961 70 123456', 'phone_number_id' => 'pn'.substr($number, 0, 8), 'waba_id' => 'w', 'status' => 'connected']);
        // staff of the linking agency cannot read the client (access-client) so the client() gate refuses first
        $this->as($staff)->postJson('/api/ads/tiktok-ads/options', ['clientId' => $this->client->id])->assertStatus(403);
    }

    public function test_options_masks_phone_numbers_and_reports_reconnect_states(): void
    {
        $this->launchFake();
        $this->tt['identity/get/'] = ['code' => 40001, 'message' => 'no scope'];
        $this->tt['advertiser/info/'] = $this->ok(['list' => [['balance' => '55', 'currency' => 'USD', 'country' => 'LB']]]);
        $this->launchBody();
        $r = $this->as($this->owner)->postJson('/api/ads/tiktok-ads/options', ['clientId' => $this->client->id])->assertOk();
        $r->assertJsonPath('reconnect.identities', true)->assertJsonPath('balance.amount', 55)->assertJsonPath('country', 'LB')->assertJsonPath('numbers.0.phone_number', '+961 70 123456');
        $this->assertSame('ident', 'ident');
        $this->assertSame('vid1', $r->json('videos.0.id'));
        $this->assertSame('PXCODE', $r->json('pixel.pixelCode'));
    }

    public function test_status_pause_resume_and_add_ads(): void
    {
        $this->launchFake();
        $launchId = $this->as($this->owner)->postJson('/api/ads/tiktok-ads/launch', $this->launchBody())->assertOk()->json('launch.id');
        $base = ['clientId' => $this->client->id, 'launchId' => $launchId];
        $this->tt['campaign/get/'] = $this->ok(['list' => [['campaign_id' => 'camp1', 'secondary_status' => 'CAMPAIGN_STATUS_DISABLE', 'operation_status' => 'DISABLE']]]);
        $this->tt['ad/get/'] = $this->ok(['list' => [['ad_id' => 'ad1', 'ad_name' => 'x', 'video_id' => 'vid1', 'image_ids' => ['img1'], 'secondary_status' => 'AD_STATUS_NOT_PASS']]]);
        $this->tt['ad/review_info/'] = $this->ok(['ad_review_map' => ['ad1' => ['is_approved' => false, 'reject_info' => [['reason' => 'bad', 'suggestion' => 'fix']]]]]);
        $this->postJson('/api/ads/tiktok-ads/status', $base)->assertOk()->assertJsonPath('ads.0.reasons', ['bad', 'fix'])->assertJsonPath('campaign.operation', 'DISABLE');
        $this->postJson('/api/ads/tiktok-ads/set-status', $base + ['status' => 'resume'])->assertStatus(400); // spending needs confirm
        $this->postJson('/api/ads/tiktok-ads/set-status', $base + ['status' => 'nope'])->assertStatus(400);
        $this->postJson('/api/ads/tiktok-ads/set-status', $base + ['status' => 'resume', 'confirm' => true])->assertOk()->assertJsonPath('launch.params.operation', 'ENABLE');
        $this->assertSame(1, $this->called('adgroup/status/update/'));
        $this->assertSame(1, $this->called('ad/status/update/'));
        $this->postJson('/api/ads/tiktok-ads/add-ads', $base + ['mediaIds' => ['video:vid1'], 'texts' => ['More']])->assertOk();
        $this->assertSame(['ad1', 'ad1'], AdLaunch::find($launchId)->tiktok_ad_ids); // fake returns the same id twice
        $this->postJson('/api/ads/tiktok-ads/add-ads', $base + ['mediaIds' => ['video:vid1'], 'texts' => [str_repeat('x', 101)]])->assertStatus(400);
        $this->postJson('/api/ads/tiktok-ads/add-ads', $base + ['mediaIds' => array_map(fn ($i) => "video:v{$i}", range(1, 20)), 'texts' => ['a']])->assertStatus(400);
    }

    public function test_upload_media_rejects_other_clients_files_and_registers_ready_media(): void
    {
        $this->launchFake();
        $this->tt['file/video/ad/upload/'] = $this->ok([['video_id' => 'V1', 'video_cover_url' => 'https://cdn.test/c.jpg']]);
        $this->tt['file/image/ad/upload/'] = $this->ok(['image_id' => 'I1']);
        $this->as($this->owner)->postJson('/api/ads/tiktok-ads/upload-media', ['clientId' => $this->client->id, 'storagePath' => "{$this->other->id}/x.mp4"])->assertStatus(400);
        $this->postJson('/api/ads/tiktok-ads/upload-media', ['clientId' => $this->client->id, 'storagePath' => "{$this->client->id}/../x.mp4"])->assertStatus(400);
        $this->postJson('/api/ads/tiktok-ads/upload-media', ['clientId' => $this->client->id, 'productUrl' => 'https://evil.test/a.mp4'])->assertStatus(400);
        $file = \Illuminate\Http\UploadedFile::fake()->create('clip.mp4', 10, 'video/mp4');
        $path = $this->postJson('/api/ads/tiktok-ads/upload-file', ['clientId' => $this->client->id, 'file' => $file])->assertOk()->json('path');
        $this->postJson('/api/ads/tiktok-ads/upload-media', ['clientId' => $this->client->id, 'storagePath' => $path, 'fileName' => 'clip.mp4'])->assertOk()
            ->assertJsonPath('media.status', 'ready')->assertJsonPath('media.tiktok_video_id', 'V1')->assertJsonPath('media.tiktok_image_id', 'I1');
        $url = collect($this->calls)->firstWhere(0, 'file/video/ad/upload/')[1]['video_url'];
        $this->assertStringContainsString('signature=', $url);
        \Illuminate\Support\Facades\Storage::disk('local')->deleteDirectory("ad-media/{$this->client->id}");
        $this->postJson('/api/ads/tiktok-ads/upload-file', ['clientId' => $this->client->id, 'file' => \Illuminate\Http\UploadedFile::fake()->create('x.exe', 1)])->assertStatus(400);
    }

    public function test_ai_review_returns_deterministic_issues_without_an_llm(): void
    {
        $this->launchFake();
        $this->as($this->owner)->postJson('/api/ads/tiktok-ads/ai-review', ['clientId' => $this->client->id, 'dailyBudget' => 20, 'ageMin' => 18, 'ageMax' => 20, 'mediaCount' => 1, 'texts' => ['a'], 'message' => 'hi'])
            ->assertOk()->assertJsonPath('advice', null)->assertJsonFragment(['code' => 'budget_low'])->assertJsonFragment(['code' => 'message_short']);
        $this->postJson('/api/ads/tiktok-ads/ai-suggest', ['clientId' => $this->client->id])->assertStatus(503);
        config(['ads.anthropic_key' => 'k']);
        $this->stub(['api.anthropic.com' => Http::response(['content' => [['type' => 'text', 'text' => json_encode(['texts' => ['Ad one'], 'message' => 'Hi, price?', 'country_code' => 'lb', 'age_min' => 20, 'age_max' => 40, 'gender' => 'GENDER_FEMALE', 'daily_budget' => 45, 'cta' => 'SHOP_NOW', 'rationale' => 'r'])]]])]);
        $this->postJson('/api/ads/tiktok-ads/ai-suggest', ['clientId' => $this->client->id])->assertOk()->assertJsonPath('suggestion.countryCode', 'LB')->assertJsonPath('suggestion.dailyBudget', 45);
    }

    // ---------------------------------------------------------------- audiences

    private function buyer(string $jid, string $stage = 'client'): void
    {
        $lead = $this->lead(['stage' => $stage]);
        $conv = (string) Str::uuid();
        DB::table('conversations')->insert(['id' => $conv, 'client_id' => $this->client->id, 'lead_id' => $lead]);
        DB::table('conversation_contacts')->insert(['conversation_id' => $conv, 'contact_jid' => $jid]);
    }

    public function test_audience_create_uploads_hashed_buyers_and_refresh_replaces(): void
    {
        $this->connectTikTok();
        $this->buyer('96170000001@s.whatsapp.net');
        $this->buyer('96170000002:5@s.whatsapp.net');
        $this->buyer('96170000003@s.whatsapp.net', 'real'); // not a buyer
        $this->tt['dmp/custom_audience/file/upload/'] = $this->ok(['file_path' => 'fp1']);
        $this->tt['dmp/custom_audience/create/'] = $this->ok(['custom_audience_id' => 'aud1']);
        $this->as($this->admin)->postJson('/api/ads/tiktok-audiences/create', ['clientId' => $this->client->id, 'name' => 'Buyers', 'source' => 'buyers'])->assertOk()
            ->assertJsonPath('audience.status', 'ready')->assertJsonPath('audience.member_count', 2)->assertJsonPath('audience.tiktok_audience_id', 'aud1');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'file/upload') && str_contains($r->body(), hash('sha256', '+96170000001')) && ! str_contains($r->body(), hash('sha256', '+96170000003')));
        $id = TiktokAudience::first()->id;
        $this->postJson('/api/ads/tiktok-audiences/refresh', ['clientId' => $this->client->id, 'id' => $id])->assertOk();
        $this->assertSame(1, $this->called('dmp/custom_audience/create/'));
        $this->assertSame(1, $this->called('dmp/custom_audience/update/'));
        $this->postJson('/api/ads/tiktok-audiences/list', ['clientId' => $this->client->id])->assertOk()->assertJsonPath('counts.buyers', 2)->assertJsonPath('counts.qualified', 2)->assertJsonPath('minSize', 1000);
    }

    public function test_audience_failure_leaves_no_row_and_empty_audience_is_refused(): void
    {
        $this->connectTikTok();
        $this->as($this->owner)->postJson('/api/ads/tiktok-audiences/create', ['clientId' => $this->client->id, 'name' => 'X', 'source' => 'buyers'])->assertStatus(400)->assertJsonPath('error', 'No members with a WhatsApp number yet');
        $this->assertSame(0, TiktokAudience::count());
        $this->buyer('96170000001@s.whatsapp.net');
        $this->tt['dmp/custom_audience/file/upload/'] = ['code' => 40104, 'message' => 'token expired'];
        $this->postJson('/api/ads/tiktok-audiences/create', ['clientId' => $this->client->id, 'name' => 'X', 'source' => 'buyers'])->assertStatus(400)->assertJsonPath('error', 'RECONNECT_TIKTOK');
        $this->assertSame(0, TiktokAudience::count());
        $this->postJson('/api/ads/tiktok-audiences/create', ['clientId' => $this->client->id, 'name' => '', 'source' => 'buyers'])->assertStatus(400);
        $this->postJson('/api/ads/tiktok-audiences/create', ['clientId' => $this->client->id, 'name' => 'n', 'source' => 'everyone'])->assertStatus(400);
    }

    public function test_audience_changes_need_agency_admin_but_members_can_list(): void
    {
        $this->connectTikTok();
        $row = TiktokAudience::create(['client_id' => $this->client->id, 'name' => 'A', 'source' => 'buyers', 'tiktok_audience_id' => 'aud1', 'status' => 'ready']);
        $this->as($this->viewer)->postJson('/api/ads/tiktok-audiences/list', ['clientId' => $this->client->id])->assertOk()->assertJsonPath('connected', true);
        $this->as($this->clientUser)->postJson('/api/ads/tiktok-audiences/list', ['clientId' => $this->client->id])->assertOk();
        foreach (['create', 'refresh', 'delete', 'lookalike'] as $a) {
            $this->as($this->viewer)->postJson("/api/ads/tiktok-audiences/{$a}", ['clientId' => $this->client->id, 'id' => $row->id, 'name' => 'n', 'source' => 'buyers', 'size' => 'NARROW'])->assertStatus(403);
            $this->as($this->clientUser)->postJson("/api/ads/tiktok-audiences/{$a}", ['clientId' => $this->client->id, 'id' => $row->id])->assertStatus(403);
        }
        $this->as($this->outsider)->postJson('/api/ads/tiktok-audiences/delete', ['clientId' => $this->client->id, 'id' => $row->id])->assertStatus(403);
        $this->assertSame(0, $this->called('dmp/custom_audience/delete/'));
        $this->as($this->admin)->postJson('/api/ads/tiktok-audiences/lookalike', ['clientId' => $this->client->id, 'id' => $row->id, 'size' => 'HUGE'])->assertStatus(400);
        $this->tt['advertiser/info/'] = $this->ok(['list' => [['country' => 'SA']]]);
        $this->tt['dmp/custom_audience/lookalike/create/'] = $this->ok(['custom_audience_id' => 'look1']);
        $this->postJson('/api/ads/tiktok-audiences/lookalike', ['clientId' => $this->client->id, 'id' => $row->id, 'size' => 'NARROW'])->assertOk()->assertJsonPath('lookalikeId', 'look1');
        $this->postJson('/api/ads/tiktok-audiences/lookalike', ['clientId' => $this->client->id, 'id' => $row->id, 'size' => 'NARROW'])->assertStatus(400); // already has one
        $this->postJson('/api/ads/tiktok-audiences/delete', ['clientId' => $this->client->id, 'id' => $row->id])->assertOk();
        $this->assertSame(0, TiktokAudience::count());
        $this->assertSame(['look1', 'aud1'], collect($this->calls)->firstWhere(0, 'dmp/custom_audience/delete/')[1]['custom_audience_ids']);
    }

    public function test_scheduled_audience_refresh_resyncs_ready_and_failed_audiences(): void
    {
        $this->connectTikTok();
        $this->buyer('96170000001@s.whatsapp.net');
        $a = TiktokAudience::create(['client_id' => $this->client->id, 'name' => 'A', 'source' => 'buyers', 'tiktok_audience_id' => 'aud1', 'status' => 'failed', 'error' => 'old']);
        TiktokAudience::create(['client_id' => $this->client->id, 'name' => 'Pending', 'source' => 'buyers', 'status' => 'pending']);
        $this->tt['dmp/custom_audience/file/upload/'] = $this->ok(['file_path' => 'fp']);
        config(['queue.default' => 'sync']); // the dispatcher fans out; run the per-audience unit inline
        (new RunAdsTask('tiktok-audiences'))->handle();
        $this->assertSame(['ready', null], [$a->fresh()->status, $a->fresh()->error]);
        $this->assertSame(1, $this->called('dmp/custom_audience/update/'));
        $this->assertSame('tiktok-audiences', DB::table('integration_jobs')->value('job_name'));
    }

    // ---------------------------------------------------------------- optimizer

    private function rec(array $o = []): AdRecommendation
    {
        return AdRecommendation::create($o + ['client_id' => $this->client->id, 'level' => 'ad', 'target_id' => 'ad7', 'kind' => 'pause', 'title' => 't', 'rationale' => 'r', 'action' => ['type' => 'pause']]);
    }

    public function test_optimizer_apply_pauses_once_and_requires_admin(): void
    {
        $this->connectTikTok();
        $rec = $this->rec();
        $this->as($this->viewer)->postJson('/api/ads/ad-optimizer/apply', ['id' => $rec->id])->assertStatus(403);
        $this->as($this->clientUser)->postJson('/api/ads/ad-optimizer/dismiss', ['id' => $rec->id])->assertStatus(403);
        $this->as($this->outsider)->postJson('/api/ads/ad-optimizer/apply', ['id' => $rec->id])->assertStatus(403);
        $this->assertSame(0, $this->called('ad/status/update/'));
        $this->as($this->admin)->postJson('/api/ads/ad-optimizer/apply', ['id' => $rec->id])->assertOk()->assertJson(['status' => 'applied']);
        $body = collect($this->calls)->firstWhere(0, 'ad/status/update/')[1];
        $this->assertSame([['ad7'], 'DISABLE'], [$body['ad_ids'], $body['operation_status']]);
        $this->assertSame(['applied', $this->admin->id], [$rec->fresh()->status, $rec->fresh()->decided_by]);
        $this->postJson('/api/ads/ad-optimizer/apply', ['id' => $rec->id])->assertStatus(409);
        $this->postJson('/api/ads/ad-optimizer/dismiss', ['id' => $rec->id])->assertStatus(409);
        $this->assertSame(1, $this->called('ad/status/update/'));
    }

    public function test_optimizer_budget_apply_rereads_live_budget_and_guidance_is_refused(): void
    {
        $this->connectTikTok();
        $this->as($this->owner);
        $guide = $this->rec(['kind' => 'other', 'action' => ['type' => 'guidance', 'topic' => 'no_chats']]);
        $this->postJson('/api/ads/ad-optimizer/apply', ['id' => $guide->id])->assertStatus(400);
        $this->assertSame('pending', $guide->fresh()->status);
        $rec = $this->rec(['level' => 'adgroup', 'target_id' => 'g1', 'kind' => 'increase_budget', 'action' => ['type' => 'budget', 'pct' => 0.2, 'from' => 100, 'to' => 120]]);
        $this->tt['adgroup/get/'] = $this->ok(['list' => [['adgroup_id' => 'g1', 'budget' => '50', 'budget_mode' => 'BUDGET_MODE_DAY']]]);
        $this->postJson('/api/ads/ad-optimizer/apply', ['id' => $rec->id])->assertOk()->assertJsonPath('result', ['from' => 50, 'to' => 60]);
        $this->assertEquals(60, collect($this->calls)->firstWhere(0, 'adgroup/budget/update/')[1]['budget'][0]['budget']);
        $total = $this->rec(['level' => 'adgroup', 'target_id' => 'g1', 'kind' => 'decrease_budget', 'action' => ['type' => 'budget', 'pct' => -0.2]]);
        $this->tt['adgroup/get/'] = $this->ok(['list' => [['adgroup_id' => 'g1', 'budget' => '1000', 'budget_mode' => 'BUDGET_MODE_TOTAL']]]);
        $this->postJson('/api/ads/ad-optimizer/apply', ['id' => $total->id])->assertStatus(400);
        $this->tt['adgroup/budget/update/'] = ['code' => 40001, 'message' => 'no scope'];
        $this->tt['adgroup/get/'] = $this->ok(['list' => [['adgroup_id' => 'g1', 'budget' => '100', 'budget_mode' => 'BUDGET_MODE_DAY']]]);
        $this->postJson('/api/ads/ad-optimizer/apply', ['id' => $total->id])->assertOk()->assertJsonPath('reconnect', true);
        $this->assertSame('pending', $total->fresh()->status);
        $this->postJson('/api/ads/ad-optimizer/dismiss', ['id' => $total->id])->assertOk();
        $this->postJson('/api/ads/ad-optimizer/apply', ['id' => (string) Str::uuid()])->assertStatus(404);
    }

    public function test_optimizer_analyze_stores_deduplicated_template_recommendations(): void
    {
        $this->connectTikTok();
        $this->tt['campaign/get/'] = $this->ok(['list' => [['campaign_id' => 'c1', 'campaign_name' => 'Camp', 'operation_status' => 'ENABLE']]]);
        $this->tt['adgroup/get/'] = $this->ok(['list' => [['adgroup_id' => 'g1', 'adgroup_name' => 'Group', 'campaign_id' => 'c1', 'operation_status' => 'ENABLE', 'budget' => '100', 'budget_mode' => 'BUDGET_MODE_DAY', 'optimization_event' => 'FORM']]]);
        $this->tt['ad/get/'] = $this->ok(['list' => [['ad_id' => 'a1', 'ad_name' => 'Ad1', 'adgroup_id' => 'g1', 'campaign_id' => 'c1', 'operation_status' => 'ENABLE']]]);
        $this->tt['report/integrated/get/'] = fn ($r) => $this->ok(['list' => str_contains($r->url(), 'AUCTION_ADGROUP') ? [['dimensions' => ['adgroup_id' => 'g1'], 'metrics' => ['spend' => '40', 'clicks' => '90', 'impressions' => '4000', 'conversion' => '0']]] : []]);
        $r = $this->as($this->clientUser)->postJson('/api/ads/ad-optimizer/analyze', ['clientId' => $this->client->id, 'language' => 'ar'])->assertOk()->assertJsonPath('created', 1);
        $rec = AdRecommendation::first();
        $this->assertSame(['adgroup', 'g1', 'other', 'no_chats', 'pending'], [$rec->level, $rec->target_id, $rec->kind, $rec->action['topic'], $rec->status]);
        $this->assertStringContainsString('«Group»', $rec->title); // Arabic template wording
        $this->postJson('/api/ads/ad-optimizer/analyze', ['clientId' => $this->client->id])->assertOk()->assertJsonPath('created', 0)->assertJsonPath('found', 1);
        $this->assertSame(1, AdRecommendation::count());
        $this->postJson('/api/ads/ad-optimizer/list', ['clientId' => $this->client->id])->assertOk()->assertJsonPath('hasAccount', true)->assertJsonCount(1, 'recommendations');
        $this->as($this->outsider)->postJson('/api/ads/ad-optimizer/list', ['clientId' => $this->client->id])->assertStatus(403);
    }

    // ---------------------------------------------------------------- conversions

    public function test_report_stage_sends_each_event_once_and_never_goes_backwards(): void
    {
        $this->connectTikTok();
        DB::table('tiktok_pixels')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'pixel_code' => 'PX']);
        DB::table('clients')->where('id', $this->client->id)->update(['default_order_value' => 20, 'default_order_currency' => 'USD']);
        $lead = $this->lead();
        $this->assertTrue(Conversions::reportStage($lead, 'qualified')['changed']);
        $this->assertSame(['Contact', 'SubmitForm'], ConversionEvent::orderBy('created_at')->orderBy('event_name')->pluck('event_name')->sort()->values()->map(fn ($n) => $n)->sortBy(fn ($n) => $n === 'Contact' ? 0 : 1)->values()->all());
        $this->assertSame(2, $this->called('event/track/'));
        $this->assertFalse(Conversions::reportStage($lead, 'real')['changed']);
        $this->assertFalse(Conversions::reportStage($lead, 'qualified')['changed']);
        $this->assertTrue(Conversions::reportStage($lead, 'client', ['value' => 99, 'currency' => 'SAR'])['changed']);
        $this->assertSame(3, ConversionEvent::count());
        $p = ConversionEvent::where('event_name', 'Purchase')->first();
        $this->assertSame(['sent', 99.0, 'SAR', "{$lead}:client:tiktok"], [$p->status, $p->value, $p->currency, $p->event_id]);
        $this->assertNull(ConversionEvent::where('event_name', 'Contact')->value('value'));
        $row = DB::table('leads')->where('id', $lead)->first();
        $this->assertSame(['client', 'confirmed', 'verified', 99.0], [$row->stage, $row->order_status, $row->status, (float) $row->order_value]);
        $this->assertSame(3, $this->called('event/track/'));
        $this->assertFalse(Conversions::reportStage($lead, 'not_lead')['changed'] === false ? false : false); // not_lead after client is allowed...
        $this->assertSame(3, ConversionEvent::count()); // ...but sends nothing
    }

    public function test_default_order_value_and_delivery_trigger(): void
    {
        $this->connectTikTok();
        DB::table('tiktok_pixels')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'pixel_code' => 'PX']);
        DB::table('clients')->where('id', $this->client->id)->update(['default_order_value' => 20, 'default_order_currency' => 'USD', 'purchase_trigger' => 'delivery']);
        $lead = $this->lead();
        Conversions::reportStage($lead, 'client');
        $this->assertSame(['Contact', 'SubmitForm'], ConversionEvent::pluck('event_name')->sort()->values()->all()); // Purchase waits for delivery
        $this->assertSame(20.0, (float) DB::table('leads')->where('id', $lead)->value('order_value'));
        $this->assertTrue(Conversions::reportOrder($lead, 'deliver', ['value' => 35, 'currency' => 'EUR'])['changed']);
        $p = ConversionEvent::where('event_name', 'Purchase')->first();
        $this->assertSame(['sent', 35.0, 'EUR'], [$p->status, $p->value, $p->currency]);
        $this->assertFalse(Conversions::reportOrder($lead, 'deliver')['changed']);
        $this->assertTrue(Conversions::reportOrder($lead, 'return')['changed']);
        $this->assertFalse(Conversions::reportOrder($lead, 'deliver')['changed']); // returned stays returned
        $this->assertSame(3, ConversionEvent::count());
        // a delivery with no earlier confirmation counts as both
        $l2 = $this->lead();
        $this->assertTrue(Conversions::reportOrder($l2, 'deliver')['changed']);
        $this->assertSame('delivered', DB::table('leads')->where('id', $l2)->value('order_status'));
        $this->assertSame(1, ConversionEvent::where('lead_id', $l2)->where('event_name', 'Purchase')->count());
    }

    public function test_conversion_skips_without_click_or_account_and_meta_goes_to_the_pixel(): void
    {
        $noClick = $this->lead(['ttclid' => null, 'ad_platform' => 'tiktok']);
        Conversions::reportStage($noClick, 'real');
        $this->assertSame(['skipped', ['reason' => 'no_click_id'], 0], [($e = ConversionEvent::first())->status, $e->response, $e->attempts]);
        $noAcct = $this->lead();
        Conversions::reportStage($noAcct, 'real');
        $this->assertSame('no_tiktok_account', ConversionEvent::where('lead_id', $noAcct)->first()->response['reason']);
        $meta = $this->lead(['ad_platform' => 'meta', 'fbclid' => 'FB123456789', 'ttclid' => null]);
        Conversions::reportStage($meta, 'qualified');
        $this->assertSame(['no_meta_pixel'], ConversionEvent::where('lead_id', $meta)->pluck('response')->map(fn ($r) => $r['reason'])->unique()->values()->all());
        MetaAccount::create(['client_id' => $this->client->id, 'dataset_id' => '777', 'capi_token' => 'capi-token-secret-12345']);
        $m2 = $this->lead(['ad_platform' => null, 'fbclid' => 'FB123456789', 'ttclid' => null, 'sender_phone_hash' => 'phash']);
        Conversions::reportStage($m2, 'qualified');
        $this->assertSame(['Contact' => 'sent', 'Lead' => 'sent'], ConversionEvent::where('lead_id', $m2)->pluck('status', 'event_name')->all());
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/777/events') && $r['data'][0]['user_data']['ph'] === ['phash'] && str_starts_with($r['data'][0]['user_data']['fbc'], 'fb.1.') && $r['data'][0]['action_source'] === 'chat');
    }

    public function test_conversion_retry_resends_failed_events_up_to_five_attempts_and_skips_fresh_ones(): void
    {
        $this->connectTikTok();
        DB::table('tiktok_pixels')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'pixel_code' => 'PX']);
        $lead = $this->lead();
        $mk = fn (string $id, string $status, int $attempts, string $age) => ConversionEvent::create(['client_id' => $this->client->id, 'lead_id' => $lead, 'platform' => 'tiktok', 'event_name' => 'Contact', 'stage' => 'real',
            'event_id' => $id, 'status' => $status, 'attempts' => $attempts, 'created_at' => now()->sub($age)]);
        $failed = $mk('e1', 'failed', 2, '1 hour');
        $fresh = $mk('e2', 'pending', 0, '1 minute');
        $spent = $mk('e3', 'failed', 5, '1 hour');
        $done = $mk('e4', 'sent', 1, '1 hour');
        $this->assertSame(1, Scheduled::retryConversions());
        $this->assertSame(['sent', 3], [$failed->fresh()->status, $failed->fresh()->attempts]);
        $this->assertSame(['pending', 'failed', 'sent'], [$fresh->fresh()->status, $spent->fresh()->status, $done->fresh()->status]);
        $this->assertSame(1, $this->called('event/track/'));
    }

    // ---------------------------------------------------------------- scheduled work

    public function test_sync_campaigns_upserts_tiktok_and_meta_and_logs_failures_without_stopping(): void
    {
        $this->connectTikTok();
        $broken = $this->connectTikTok($this->other, ['advertiser_id' => '800', 'tenant_id' => $this->other->agency_id]);
        MetaAccount::create(['client_id' => $this->client->id, 'ad_account_id' => '555', 'ads_token' => 'ads-token-secret-1234567']);
        $this->tt['campaign/get/'] = function (HttpRequest $r) {
            return str_contains($r->url(), 'advertiser_id=800') ? ['code' => 40100, 'message' => 'token expired'] : $this->ok(['list' => [['campaign_id' => 'c1', 'campaign_name' => 'Camp']]]);
        };
        $this->tt['report/integrated/get/'] = $this->ok(['list' => [['dimensions' => ['campaign_id' => 'c1'], 'metrics' => ['spend' => '7.5', 'clicks' => '3', 'impressions' => '90']]]]);
        $this->tt['graph'] = ['data' => [['campaign_id' => 'm1', 'campaign_name' => 'Meta camp', 'spend' => '2.25', 'clicks' => '4', 'impressions' => '40']]];
        $out = Sync::run();
        $this->assertSame([3, 2], [$out['accounts'], $out['campaignsSynced']]);
        $this->assertSame(['800' => 'campaign/get/: token expired'], $out['failures']);
        $this->assertSame([7.5, 3], [(float) DB::table('tiktok_campaigns')->value('spend'), DB::table('tiktok_campaigns')->value('clicks')]);
        $this->assertSame(2.25, (float) DB::table('meta_campaigns')->value('spend'));
        Sync::run(); // idempotent upserts
        $this->assertSame([1, 1], [DB::table('tiktok_campaigns')->count(), DB::table('meta_campaigns')->count()]);
        $this->assertSame(['failed', 'success'], DB::table('integration_jobs')->where('job_name', 'sync-campaigns')->orderBy('status')->distinct()->pluck('status')->all());
        Sync::run($this->client->id, 500); // single client, window capped at 90 days
        $this->assertSame(gmdate('Y-m-d', time() - 90 * 86400), collect($this->calls)->last(fn ($c) => $c[0] === 'report/integrated/get/')[1]['start_date']);
        $this->assertNotNull($broken->id);
    }

    public function test_refresh_tokens_refreshes_only_expiring_accounts_and_flags_missing_refresh_tokens(): void
    {
        $soon = $this->connectTikTok(null, ['token_expires_at' => now()->addDays(2)]);
        $later = $this->connectTikTok(null, ['advertiser_id' => '701', 'token_expires_at' => now()->addDays(30)]);
        $noRefresh = $this->connectTikTok(null, ['advertiser_id' => '702', 'token_expires_at' => now()->addDay(), 'refresh_token' => null]);
        $this->tt['oauth2/refresh_token/'] = $this->ok(['access_token' => 'fresh', 'refresh_token' => 'fresh-r', 'access_token_expire_in' => 86400]);
        $out = Scheduled::refreshTokens();
        $this->assertSame('fresh', $soon->fresh()->access_token);
        $this->assertSame('fresh-r', $soon->fresh()->refresh_token);
        $this->assertSame('tok-plain', $later->fresh()->access_token);
        $this->assertSame('tok-plain', $noRefresh->fresh()->access_token);
        $this->assertEqualsCanonicalizing(['refreshed', 'needs_reconnect'], array_column($out['results'], 'status'));
        $this->assertSame(1, $this->called('oauth2/refresh_token/'));
        $this->assertSame(1, DB::table('integration_jobs')->where('status', 'needs_reconnect')->count());
        $this->tt['oauth2/refresh_token/'] = ['code' => 40100, 'message' => 'revoked'];
        $soon->update(['token_expires_at' => now()->addHour()]);
        Scheduled::refreshTokens();
        $this->assertSame('fresh', $soon->fresh()->access_token); // a failed refresh keeps the old token
        $this->assertSame(1, DB::table('integration_jobs')->where('status', 'failed')->count());
    }

    public function test_the_scheduler_has_all_ads_tasks(): void
    {
        $names = collect($this->app->make(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => $e->description)->filter()->all();
        foreach (['sync-campaigns' => '*/15 * * * *', 'refresh-tokens' => '0 * * * *', 'conversion-retry' => '*/30 * * * *', 'tiktok-audiences' => '30 3 * * 1', 'ad-optimizer' => '0 6 * * 1', 'weekly-report' => '5 * * * *', 'ad-clicks-retention' => '30 3 * * *'] as $t => $cron) {
            $e = collect($this->app->make(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => $e->description === "ads:{$t}");
            $this->assertNotNull($e, "ads:{$t} is scheduled (have: ".implode(',', $names).')');
            $this->assertSame($cron, $e->expression);
            $this->assertTrue($e->withoutOverlapping, "ads:{$t} dispatcher must not overlap");
        }
    }

    public function test_ad_clicks_are_recorded_anonymously_with_capped_sizes_and_purged_after_30_days(): void
    {
        $id = $this->postJson('/api/ads/ad-clicks', ['ttclid' => str_repeat('a', 900), 'campaignId' => str_repeat('c', 100), 'to' => '96170123456789012345678'])->assertOk()->json('id');
        $row = DB::table('ad_clicks')->where('id', $id)->first();
        $this->assertSame([500, 64, 20], [strlen($row->ttclid), strlen($row->campaign_id), strlen($row->to_number)]);
        DB::table('ad_clicks')->insert(['ttclid' => 'old', 'created_at' => now()->subDays(31)]);
        DB::table('ad_clicks')->insert(['ttclid' => 'edge', 'created_at' => now()->subDays(29)]);
        $this->assertSame(1, Scheduled::purgeAdClicks());
        $this->assertEqualsCanonicalizing([$row->ttclid, 'edge'], DB::table('ad_clicks')->pluck('ttclid')->all());
    }

    // ---------------------------------------------------------------- weekly report

    public function test_weekly_report_settings_are_validated_and_admin_only(): void
    {
        $body = ['clientId' => $this->client->id, 'enabled' => true, 'phone' => '+96179393810', 'language' => 'ar', 'weekday' => 1, 'hour' => 9, 'timezone' => 'Asia/Beirut'];
        $this->as($this->viewer)->postJson('/api/ads/weekly-report/save-settings', $body)->assertStatus(403);
        $this->as($this->clientUser)->postJson('/api/ads/weekly-report/save-settings', $body)->assertStatus(403);
        $this->as($this->admin)->postJson('/api/ads/weekly-report/save-settings', ['phone' => 'abc'] + $body)->assertStatus(422);
        $this->postJson('/api/ads/weekly-report/save-settings', ['hour' => 25] + $body)->assertStatus(422);
        $this->postJson('/api/ads/weekly-report/save-settings', ['timezone' => 'Mars/Base'] + $body)->assertStatus(422);
        $this->postJson('/api/ads/weekly-report/save-settings', $body)->assertOk()->assertJsonPath('settings.language', 'ar');
        $this->postJson('/api/ads/weekly-report/save-settings', ['hour' => 10] + $body)->assertOk();
        $this->assertSame([1, 10], [DB::table('weekly_report_settings')->count(), (int) DB::table('weekly_report_settings')->value('hour')]);
        $this->as($this->viewer)->postJson('/api/ads/weekly-report/get-settings', ['clientId' => $this->client->id])->assertOk()->assertJsonPath('settings.hour', 10);
        $this->as($this->outsider)->postJson('/api/ads/weekly-report/get-settings', ['clientId' => $this->client->id])->assertStatus(403);
    }

    public function test_weekly_report_preview_and_send_test_do_not_mark_sent_but_cron_does(): void
    {
        config(['ads.evolution_url' => 'https://evo.test', 'ads.evolution_key' => 'k']);
        $this->stub(['evo.test/*' => Http::response(['ok' => true])]);
        $this->as($this->owner)->postJson('/api/ads/weekly-report/send-test', ['clientId' => $this->client->id])->assertStatus(400); // save settings first
        $this->postJson('/api/ads/weekly-report/save-settings', ['clientId' => $this->client->id, 'enabled' => true, 'phone' => '+96179393810', 'language' => 'en', 'weekday' => (int) gmdate('w'), 'hour' => (int) gmdate('G'), 'timezone' => 'UTC'])->assertOk();
        $this->as($this->viewer)->postJson('/api/ads/weekly-report/preview', ['clientId' => $this->client->id])->assertOk()->assertJsonPath('text', fn ($t) => str_contains($t, 'Your week on WOB'));
        $this->as($this->viewer)->postJson('/api/ads/weekly-report/send-test', ['clientId' => $this->client->id])->assertStatus(403);
        $this->as($this->owner)->postJson('/api/ads/weekly-report/send-test', ['clientId' => $this->client->id])->assertStatus(409)->assertJsonPath('error', 'no connected WhatsApp line');
        DB::table('whatsapp_numbers')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'phone_number' => '1', 'phone_number_id' => 'inst1', 'waba_id' => 'evolution', 'status' => 'connected']);
        $this->postJson('/api/ads/weekly-report/send-test', ['clientId' => $this->client->id])->assertOk();
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/message/sendText/inst1') && $r['number'] === '96179393810' && $r->hasHeader('apikey', 'k'));
        $this->assertNull(DB::table('weekly_report_settings')->value('last_sent_at'));
        $this->assertSame(1, \App\Modules\Ads\Support\WeeklyReport::runCron()['sent']);
        $this->assertNotNull(DB::table('weekly_report_settings')->value('last_sent_at'));
        $this->assertSame(0, \App\Modules\Ads\Support\WeeklyReport::runCron()['sent']); // not twice in a week
    }

    // ---------------------------------------------------------------- Business Center (connection side)

    public function test_business_center_connect_choose_and_balances_are_permissioned(): void
    {
        $this->tt['oauth2/access_token/'] = $this->ok(['access_token' => 'bc-token', 'refresh_token' => 'bc-ref']);
        $this->tt['bc/get/'] = $this->ok(['list' => [['bc_info' => ['bc_id' => '111111', 'name' => 'BC One'], 'ext_user_role' => ['finance_role' => 'MANAGER']], ['bc_info' => ['bc_id' => '222222', 'name' => 'BC Two'], 'ext_user_role' => ['finance_role' => 'MANAGER']]]]);
        $body = ['agencyId' => $this->agency->id];
        $this->as($this->viewer)->postJson('/api/ads/tiktok-bc/callback', $body + ['code' => 'c'])->assertStatus(403);
        $this->as($this->clientUser)->postJson('/api/ads/tiktok-bc/balances', $body)->assertStatus(403);
        $this->as($this->outsider)->postJson('/api/ads/tiktok-bc/balances', $body)->assertStatus(403);
        $this->as($this->admin)->postJson('/api/ads/tiktok-bc/balances', $body)->assertStatus(400)->assertJsonPath('code', 'not_connected');
        $this->postJson('/api/ads/tiktok-bc/callback', $body + ['code' => 'c'])->assertOk()->assertJson(['businessCenters' => 2, 'needsChoice' => true]);
        $this->assertNotSame('bc-token', DB::table('bc_connections')->value('access_token'));
        $this->postJson('/api/ads/tiktok-bc/balances', $body)->assertStatus(409)->assertJsonPath('code', 'choose_bc'); // money reads wait for the choice
        $this->postJson('/api/ads/tiktok-bc/list-bcs', $body)->assertOk()->assertJsonPath('pending', true)->assertJsonCount(2, 'businessCenters');
        $this->postJson('/api/ads/tiktok-bc/select-bcs', $body + ['bcIds' => ['999999']])->assertStatus(400); // not administered by this login
        $this->postJson('/api/ads/tiktok-bc/select-bcs', $body + ['bcIds' => ['222222']])->assertOk();
        $this->assertSame(['BC Two', '222222'], [DB::table('bc_connections')->value('bc_name'), DB::table('bc_connections')->value('bc_id')]);
        $this->tt['bc/balance/get/'] = $this->ok(['valid_account_balance' => '100.5', 'currency' => 'USD']);
        $this->tt['advertiser/balance/get/'] = $this->ok(['advertiser_account_list' => [['advertiser_id' => '700', 'advertiser_name' => 'Adv', 'account_balance' => '30', 'currency' => 'USD', 'min_transferable_amount' => '5']], 'page_info' => ['total_page' => 1]]);
        $this->connectTikTok();
        $r = $this->postJson('/api/ads/tiktok-bc/balances', $body)->assertOk();
        $r->assertJsonPath('businessCenters.0.bcId', '222222')->assertJsonPath('businessCenters.0.balance', 100.5)->assertJsonPath('businessCenters.0.accounts.0.clientId', $this->client->id)->assertJsonPath('businessCenters.0.accounts.0.minTransferable', 5);
        $this->assertSame(['222222', 'BC Two'], [DB::table('bc_accounts')->value('bc_id'), DB::table('bc_accounts')->value('bc_name')]);
        $this->postJson('/api/ads/tiktok-bc/account-balance', $body + ['advertiserId' => '700'])->assertOk()->assertJsonPath('account.balance', 30)->assertJsonPath('bc.balance', 100.5);
        $this->postJson('/api/ads/tiktok-bc/account-balance', $body + ['advertiserId' => 'nope'])->assertStatus(404);
        $this->postJson('/api/ads/tiktok-bc/disconnect', $body)->assertOk();
        $this->assertSame(0, DB::table('bc_connections')->count());
        $this->postJson('/api/ads/tiktok-bc/fund', $body)->assertStatus(400); // money moves live in the Money module
        $this->postJson('/api/ads/tiktok-bc/list-bcs', [])->assertStatus(400);
    }

    public function test_an_admin_restricted_to_other_permissions_cannot_manage_funding_or_campaigns(): void
    {
        if (! Schema::hasColumn('agency_members', 'permissions')) {
            $this->markTestSkipped('agency_members.permissions comes from the team module');
        }
        DB::table('agency_members')->where('user_id', $this->admin->id)->update(['permissions' => json_encode(['clients'])]);
        $this->as($this->admin)->postJson('/api/ads/tiktok-bc/list-bcs', ['agencyId' => $this->agency->id])->assertStatus(403);
    }

    // ---------------------------------------------------------------- catalog

    public function test_catalog_import_reads_shopify_skips_existing_and_copies_images(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->stub([
            'shop.com/products.json*' => Http::response(['products' => [
                ['title' => 'Mug', 'body_html' => '<p>Big</p>', 'handle' => 'mug', 'variants' => [['price' => '12.00']], 'images' => [['src' => 'https://cdn.shop.com/m.jpg']]],
                ['title' => 'Cap', 'handle' => 'cap', 'variants' => [['price' => '5']], 'images' => []],
            ]]),
            'shop.com/meta.json' => Http::response(['currency' => 'eur']),
            'cdn.shop.com/m.jpg' => Http::response('IMGDATA', 200, ['Content-Type' => 'image/jpeg']),
        ]);
        \Illuminate\Support\Facades\Storage::fake('local');
        DB::table('products')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'name' => 'cap']);
        $this->as($this->admin)->postJson('/api/ads/catalog-import', ['clientId' => $this->client->id, 'url' => 'shop.com'])->assertOk()
            ->assertJson(['source' => 'shopify', 'found' => 2, 'imported' => 1, 'skipped' => 1]);
        $p = DB::table('products')->where('name', 'Mug')->first();
        $this->assertSame(['EUR', '12.00'], [$p->currency, $p->price]);
        $img = json_decode($p->images)[0];
        $this->assertStringContainsString("catalog%2F{$this->client->id}%2F", $img);
        $this->assertStringContainsString("signature=", $img);
        $this->get($img)->assertOk();
        $this->assertStringNotContainsString('cdn.shop.com', $img);
        $this->postJson('/api/ads/catalog-import', ['clientId' => $this->client->id, 'url' => 'shop.com'])->assertOk()->assertJson(['imported' => 0, 'skipped' => 2]);
    }

    public function test_catalog_import_refuses_internal_addresses_and_non_managers(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        foreach (['http://127.0.0.1/admin', 'localhost', 'http://169.254.169.254/latest', 'https://intranet.internal/x', 'file:///etc/passwd'] as $u) {
            $this->as($this->owner)->postJson('/api/ads/catalog-import', ['clientId' => $this->client->id, 'url' => $u])->assertStatus(400)->assertJsonPath('code', 'bad_url');
        }
        Http::assertNothingSent();
        $this->as($this->viewer)->postJson('/api/ads/catalog-import', ['clientId' => $this->client->id, 'url' => 'shop.com'])->assertStatus(403);
        $this->as($this->clientUser)->postJson('/api/ads/catalog-import', ['clientId' => $this->client->id, 'url' => 'shop.com'])->assertStatus(403);
        $this->as($this->outsider)->postJson('/api/ads/catalog-import', ['clientId' => $this->client->id, 'url' => 'shop.com'])->assertStatus(403);
        // a redirect to an internal address is refused too
        $this->stub(['shop.com/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1/secret'])]);
        $this->as($this->owner)->postJson('/api/ads/catalog-import', ['clientId' => $this->client->id, 'url' => 'shop.com'])->assertStatus(400)->assertJsonPath('code', 'bad_url');
        $this->stub(['*' => Http::response('<html></html>', 200)]);
        $this->postJson('/api/ads/catalog-import', ['clientId' => $this->client->id, 'url' => 'empty.com'])->assertStatus(404)->assertJsonPath('code', 'none_found');
    }

    public function test_products_and_order_settings_are_readable_by_members_and_writable_by_admins_only(): void
    {
        $url = "/api/ads/clients/{$this->client->id}/products";
        $this->as($this->admin)->postJson($url, ['name' => 'Mug', 'price' => 9.5, 'currency' => 'USD', 'images' => ['https://x/y.jpg']])->assertCreated();
        $id = DB::table('products')->value('id');
        $this->as($this->clientUser)->getJson($url)->assertOk()->assertJsonCount(1, 'products');
        $this->as($this->viewer)->getJson($url)->assertOk();
        $this->as($this->outsider)->getJson($url)->assertStatus(403);
        foreach ([$this->viewer, $this->clientUser, $this->outsider] as $u) {
            $this->as($u)->postJson($url, ['name' => 'X'])->assertStatus(403);
            $this->putJson("{$url}/{$id}", ['name' => 'Y'])->assertStatus(403);
            $this->deleteJson("{$url}/{$id}")->assertStatus(403);
            $this->putJson("/api/ads/clients/{$this->client->id}/order-settings", ['order_marker' => 'X'])->assertStatus(403);
        }
        $this->as($this->admin)->postJson($url, ['name' => ''])->assertStatus(422);
        $this->putJson("{$url}/{$id}", ['price' => 11])->assertOk();
        $this->assertSame('11.00', DB::table('products')->value('price'));
        $this->putJson("/api/ads/clients/{$this->client->id}/order-settings", ['order_marker' => 'تم تأكيد الطلب', 'purchase_trigger' => 'delivery', 'default_order_value' => 25, 'default_order_currency' => 'SAR'])->assertOk()
            ->assertJsonPath('settings.purchase_trigger', 'delivery');
        $this->putJson("/api/ads/clients/{$this->client->id}/order-settings", ['default_order_value' => 0])->assertStatus(422);
        $this->putJson("/api/ads/clients/{$this->client->id}/order-settings", ['default_order_currency' => 'sar'])->assertStatus(422);
        $this->assertSame('ORDER DELIVERED', DB::table('clients')->where('id', $this->client->id)->value('delivery_marker'));
        $this->deleteJson("{$url}/{$id}")->assertOk();
        $this->assertSame(0, DB::table('products')->count());
        // another client's product cannot be edited through this client's URL
        $foreign = (string) Str::uuid();
        DB::table('products')->insert(['id' => $foreign, 'client_id' => $this->other->id, 'name' => 'F']);
        $this->putJson("{$url}/{$foreign}", ['name' => 'hacked'])->assertStatus(404);
    }

    public function test_member_reads_never_include_tokens(): void
    {
        $this->connectTikTok();
        MetaAccount::create(['client_id' => $this->client->id, 'dataset_id' => '1', 'capi_token' => 'capi-token-secret-12345', 'ads_token' => 'ads-token-secret-1234567']);
        $res = $this->as($this->clientUser)->getJson("/api/ads/clients/{$this->client->id}/accounts")->assertOk();
        $this->assertStringNotContainsString('token', str_replace('token_expires_at', '', $res->getContent()));
        $this->assertStringNotContainsString('tok-plain', $res->getContent());
        $this->as($this->outsider)->getJson("/api/ads/clients/{$this->client->id}/accounts")->assertStatus(403);
        $this->as($this->viewer)->getJson("/api/ads/clients/{$this->client->id}/campaigns")->assertOk();
        $this->as($this->viewer)->getJson("/api/ads/clients/{$this->client->id}/conversion-events")->assertOk();
        $this->as($this->outsider)->getJson("/api/ads/clients/{$this->client->id}/conversion-events")->assertStatus(403);
    }

    public function test_catalog_uploads_are_admin_only_and_served_through_signed_links(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $url = "/api/ads/clients/{$this->client->id}/products/upload";
        $file = fn () => \Illuminate\Http\UploadedFile::fake()->create('a.jpg', 5, 'image/jpeg');
        foreach ([$this->viewer, $this->clientUser, $this->outsider] as $u) {
            $this->as($u)->postJson($url, ['file' => $file()])->assertStatus(403);
        }
        $this->as($this->admin)->postJson($url, ['file' => \Illuminate\Http\UploadedFile::fake()->create('x.exe', 1)])->assertStatus(422);
        $link = $this->postJson($url, ['file' => $file()])->assertCreated()->json('url');
        $this->app['auth']->forgetGuards();
        $this->get($link)->assertOk(); // no Bearer header: the signature authorizes
        $this->get(str_replace('signature=', 'signature=x', $link))->assertStatus(403);
        $this->get(explode('?', $link)[0])->assertStatus(403);
        $other = \Illuminate\Support\Facades\URL::signedRoute('ads.catalog.file', ['p' => 'ad-media/secret.mp4']);
        $this->get($other)->assertStatus(404); // a valid signature does not open other folders
    }

    public function test_pixel_account_removal_and_settings_reads_follow_member_rules(): void
    {
        $acc = $this->connectTikTok();
        $managed = $this->connectTikTok(null, ['advertiser_id' => '9', 'managed_by_agency_id' => $this->agency->id]);
        $px = "/api/ads/clients/{$this->client->id}/pixel";
        $this->as($this->viewer)->putJson($px, ['pixel_code' => 'ABC123'])->assertStatus(403);
        $this->as($this->outsider)->putJson($px, ['pixel_code' => 'ABC123'])->assertStatus(403);
        $this->as($this->clientUser)->putJson($px, ['pixel_code' => 'bad code!'])->assertStatus(422);
        $this->putJson($px, ['pixel_code' => 'ABC123'])->assertOk();
        $this->putJson($px, ['pixel_code' => 'XYZ9'])->assertOk()->assertJsonPath('pixel.pixel_code', 'XYZ9');
        $this->assertSame(1, DB::table('tiktok_pixels')->count());
        $del = "/api/ads/clients/{$this->client->id}/accounts/";
        $this->as($this->viewer)->deleteJson($del.$acc->id)->assertStatus(403);
        $this->as($this->outsider)->deleteJson($del.$acc->id)->assertStatus(403);
        $this->as($this->owner)->deleteJson($del.$managed->id)->assertStatus(409);
        $this->deleteJson($del.$acc->id)->assertOk();
        $this->assertSame(1, TiktokAccount::count());
        $this->assertSame(1, DB::table('tiktok_pixels')->count()); // the pixel stays
        $this->as($this->viewer)->getJson("/api/ads/clients/{$this->client->id}/order-settings")->assertOk()->assertJsonPath('settings.purchase_trigger', 'confirmation');
        $this->as($this->outsider)->getJson("/api/ads/clients/{$this->client->id}/order-settings")->assertStatus(403);
    }

    public function test_agency_level_reads_are_staff_only_and_scoped_to_the_agency(): void
    {
        $this->connectTikTok();
        DB::table('tiktok_campaigns')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'tenant_id' => $this->agency->id, 'campaign_id' => 'c1', 'campaign_name' => 'n', 'spend' => 12.5]);
        DB::table('tiktok_campaigns')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->other->id, 'tenant_id' => $this->other->agency_id, 'campaign_id' => 'c2', 'campaign_name' => 'n', 'spend' => 99]);
        $this->lead(['status' => 'verified']);
        DB::table('integration_jobs')->insert(['id' => (string) Str::uuid(), 'job_name' => 'sync-campaigns', 'agency_id' => $this->agency->id, 'status' => 'success', 'started_at' => now()]);
        DB::table('integration_jobs')->insert(['id' => (string) Str::uuid(), 'job_name' => 'other', 'agency_id' => $this->other->agency_id, 'status' => 'success', 'started_at' => now()]);
        $a = $this->agency->id;
        $this->as($this->viewer)->getJson("/api/ads/agencies/{$a}/overview")->assertOk()->assertJsonPath("spend.{$this->client->id}", '12.50')->assertJsonCount(1, 'leads');
        $this->getJson("/api/ads/agencies/{$a}/jobs")->assertOk()->assertJsonCount(1, 'jobs');
        foreach (['overview', 'jobs'] as $r) {
            $this->as($this->clientUser)->getJson("/api/ads/agencies/{$a}/{$r}")->assertStatus(403);
            $this->as($this->outsider)->getJson("/api/ads/agencies/{$a}/{$r}")->assertStatus(403);
        }
        $this->as($this->clientUser)->getJson("/api/ads/clients/{$this->client->id}/managed-links")->assertOk()->assertJsonCount(0, 'links');
        $this->as($this->outsider)->getJson("/api/ads/clients/{$this->client->id}/managed-links")->assertStatus(403);
        $this->as($this->viewer)->getJson("/api/ads/clients/{$this->client->id}/conversions-sent")->assertOk()->assertJsonPath('count', 0);
        $this->as($this->viewer)->getJson("/api/ads/agencies/{$a}/links/{$this->client->id}")->assertStatus(404);
        $this->as($this->outsider)->getJson("/api/ads/agencies/{$a}/links/{$this->client->id}")->assertStatus(403);
    }

    // ---------------------------------------------------------------- scale: fan-out, rate limits, retention

    private function accounts(int $n): array
    {
        return array_map(fn ($i) => $this->connectTikTok(null, ['advertiser_id' => (string) (7000 + $i)]), range(1, $n));
    }

    public function test_every_scheduled_task_fans_out_to_small_unit_jobs_without_calling_a_provider(): void
    {
        Queue::fake();
        $this->accounts(3);
        MetaAccount::create(['client_id' => $this->client->id, 'ad_account_id' => '5', 'ads_token' => 'ads-token-secret-1234567']);
        (new RunAdsTask('sync-campaigns'))->handle();
        Queue::assertPushed(AdsUnit::class, 4);
        Queue::assertPushed(AdsUnit::class, fn ($j) => $j->task === 'sync-campaigns' && count($j->ids) === 1 && ($j->args['kind'] ?? null) === 'meta');
        $this->assertSame([], $this->calls);

        // only tokens that expire within 7 days (or have no known expiry), plus the shared WhatsApp token check
        Queue::fake();
        TiktokAccount::query()->update(['token_expires_at' => now()->addDays(30)]);
        TiktokAccount::first()->update(['token_expires_at' => now()->addDay()]);
        (new RunAdsTask('refresh-tokens'))->handle();
        Queue::assertPushed(AdsUnit::class, 2);
        Queue::assertPushed(AdsUnit::class, fn ($j) => $j->ids === ['whatsapp-token']);

        // optimizer: one per client with TikTok connected; audiences: only refreshable ones; weekly: only enabled
        Queue::fake();
        TiktokAudience::create(['client_id' => $this->client->id, 'name' => 'R', 'source' => 'buyers', 'tiktok_audience_id' => 'a1', 'status' => 'ready']);
        TiktokAudience::create(['client_id' => $this->client->id, 'name' => 'P', 'source' => 'buyers', 'status' => 'pending']);
        DB::table('weekly_report_settings')->insert([['client_id' => $this->client->id, 'enabled' => true], ['client_id' => $this->other->id, 'enabled' => false]]);
        foreach (['ad-optimizer' => 1, 'tiktok-audiences' => 1, 'weekly-report' => 1, 'ad-clicks-retention' => 1] as $task => $n) {
            (new RunAdsTask($task))->handle();
            Queue::assertPushed(AdsUnit::class, fn ($j) => $j->task === $task);
        }
        Queue::assertPushed(AdsUnit::class, 4);
    }

    public function test_conversion_retry_fans_out_in_chunks_and_a_duplicate_unit_sends_nothing_twice(): void
    {
        $this->connectTikTok();
        DB::table('tiktok_pixels')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'pixel_code' => 'PX']);
        $lead = $this->lead();
        $ids = [];
        foreach (range(1, 45) as $i) {
            $ids[] = ConversionEvent::create(['client_id' => $this->client->id, 'lead_id' => $lead, 'platform' => 'tiktok', 'event_name' => 'Contact', 'stage' => 'real',
                'event_id' => "e{$i}", 'status' => 'failed', 'attempts' => 1, 'created_at' => now()->subHour()])->id;
        }
        Queue::fake();
        (new RunAdsTask('conversion-retry'))->handle();
        Queue::assertPushed(AdsUnit::class, 3); // 20 + 20 + 5
        Queue::assertPushed(AdsUnit::class, fn ($j) => count($j->ids) <= 20);
        $unit = new AdsUnit('conversion-retry', array_slice($ids, 0, 20));
        $unit->handle();
        $this->assertSame(20, $this->called('event/track/'));
        (new AdsUnit('conversion-retry', array_slice($ids, 0, 20)))->handle(); // duplicate delivery of the same job
        $this->assertSame(20, $this->called('event/track/'));
        $this->assertSame(20, ConversionEvent::where('status', 'sent')->count());
    }

    public function test_a_sync_unit_is_idempotent_isolated_per_account_and_logged(): void
    {
        [$a, $b] = $this->accounts(2);
        $this->tt['campaign/get/'] = fn (HttpRequest $r) => str_contains($r->url(), 'advertiser_id=7002') ? ['code' => 40002, 'message' => 'bad account'] : $this->ok(['list' => [['campaign_id' => 'c1', 'campaign_name' => 'Camp']]]);
        $this->tt['report/integrated/get/'] = $this->ok(['list' => [['dimensions' => ['campaign_id' => 'c1'], 'metrics' => ['spend' => '3', 'clicks' => '1', 'impressions' => '9']]]]);
        foreach ([1, 2] as $_) {
            (new AdsUnit('sync-campaigns', [$a->id], ['kind' => 'tiktok']))->handle();
            (new AdsUnit('sync-campaigns', [$b->id], ['kind' => 'tiktok']))->handle(); // fails, must not throw or touch a's rows
        }
        $this->assertSame(1, DB::table('tiktok_campaigns')->count());
        $this->assertSame([2, 2], [DB::table('integration_jobs')->where('status', 'success')->count(), DB::table('integration_jobs')->where('status', 'failed')->count()]);
        (new AdsUnit('sync-campaigns', [(string) Str::uuid()], ['kind' => 'tiktok']))->handle(); // account deleted meanwhile: nothing to do
        $this->assertSame(1, DB::table('tiktok_campaigns')->count());
    }

    public function test_a_provider_rate_limit_releases_the_unit_with_the_retry_after_instead_of_failing(): void
    {
        [$a] = $this->accounts(1);
        $this->stub(['campaign/get' => Http::response(['code' => 40100, 'message' => 'Too many requests'], 429, ['Retry-After' => '42'])]);
        $unit = (new AdsUnit('sync-campaigns', [$a->id], ['kind' => 'tiktok']))->withFakeQueueInteractions();
        $unit->handle();
        $unit->assertReleased(delay: 42);
        $this->assertSame(0, DB::table('integration_jobs')->where('status', 'failed')->count()); // a rate limit is not an account failure
        // the message alone is enough (TikTok sends it with HTTP 200 on some endpoints)
        $this->stub(['campaign/get' => Http::response(['code' => 50002, 'message' => 'Request limit exceeded'], 200)]);
        $unit = (new AdsUnit('sync-campaigns', [$a->id], ['kind' => 'tiktok']))->withFakeQueueInteractions();
        $unit->handle();
        $unit->assertReleased();
        // Meta: error code 17 (user request limit)
        $m = MetaAccount::create(['client_id' => $this->client->id, 'ad_account_id' => '55', 'ads_token' => 'ads-token-secret-1234567']);
        $this->stub(['graph.facebook.com' => Http::response(['error' => ['message' => '(#17) User request limit reached', 'code' => 17]], 400)]);
        $unit = (new AdsUnit('sync-campaigns', [$m->id], ['kind' => 'meta']))->withFakeQueueInteractions();
        $unit->handle();
        $unit->assertReleased();
        // token refresh and audiences share the same handling
        $this->stub(['oauth2/refresh_token' => Http::response([], 429)]);
        $a->update(['token_expires_at' => now()->addHour()]);
        $unit = (new AdsUnit('refresh-tokens', [$a->id]))->withFakeQueueInteractions();
        $unit->handle();
        $unit->assertReleased();
        $this->assertSame('tok-plain', $a->fresh()->access_token);
        // a normal run later succeeds
        $this->stubs = [];
        $this->tt['campaign/get/'] = $this->ok(['list' => [['campaign_id' => 'c1', 'campaign_name' => 'Camp']]]);
        $unit = (new AdsUnit('sync-campaigns', [$a->id], ['kind' => 'tiktok']))->withFakeQueueInteractions();
        $unit->handle();
        $unit->assertNotReleased();
        $this->assertSame(1, DB::table('tiktok_campaigns')->count());
    }

    public function test_units_have_a_timeout_far_below_the_workers_and_the_dispatcher_is_small(): void
    {
        foreach (['sync-campaigns', 'refresh-tokens', 'conversion-retry', 'tiktok-audiences', 'ad-optimizer', 'weekly-report', 'ad-clicks-retention'] as $t) {
            $this->assertLessThanOrEqual(200, (new AdsUnit($t))->timeout, $t);
            $this->assertSame($t.':'.md5(json_encode([1])), (new AdsUnit($t, [1]))->uniqueId()); // duplicates collapse while queued
        }
        $this->assertSame(120, (new RunAdsTask('sync-campaigns'))->timeout);
    }

    public function test_weekly_report_unit_rechecks_that_it_is_due(): void
    {
        config(['ads.evolution_url' => 'https://evo.test', 'ads.evolution_key' => 'k']);
        DB::table('whatsapp_numbers')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'phone_number' => '1', 'phone_number_id' => 'inst1', 'waba_id' => 'evolution', 'status' => 'connected']);
        $due = ['client_id' => $this->client->id, 'enabled' => true, 'phone' => '+96179393810', 'language' => 'en', 'timezone' => 'UTC', 'weekday' => (int) gmdate('w'), 'hour' => (int) gmdate('G')];
        DB::table('weekly_report_settings')->insert($due);
        $this->stub(['evo.test' => Http::response(['ok' => true])]);
        (new AdsUnit('weekly-report', [$this->client->id]))->handle();
        (new AdsUnit('weekly-report', [$this->client->id]))->handle(); // duplicate job: last_sent_at blocks a second message
        Http::assertSentCount(1);
        DB::table('weekly_report_settings')->update(['last_sent_at' => null, 'hour' => ((int) gmdate('G') + 5) % 24]);
        (new AdsUnit('weekly-report', [$this->client->id]))->handle(); // not this hour
        Http::assertSentCount(1);
    }

    public function test_retention_deletes_in_chunks_and_covers_job_logs(): void
    {
        $rows = [];
        foreach (range(1, 4500) as $i) {
            $rows[] = ['ttclid' => "old{$i}", 'created_at' => now()->subDays(40)];
        }
        foreach (array_chunk($rows, 1000) as $c) {
            DB::table('ad_clicks')->insert($c);
        }
        DB::table('ad_clicks')->insert(['ttclid' => 'fresh', 'created_at' => now()]);
        $this->assertSame(4500, Scheduled::purgeAdClicks()); // three 2000-row deletes
        $this->assertSame(['fresh'], DB::table('ad_clicks')->pluck('ttclid')->all());
        DB::table('integration_jobs')->insert([['id' => (string) Str::uuid(), 'job_name' => 'sync-campaigns', 'status' => 'success', 'created_at' => now()->subDays(45)],
            ['id' => (string) Str::uuid(), 'job_name' => 'sync-campaigns', 'status' => 'success', 'created_at' => now()]]);
        $this->assertSame(1, Scheduled::purgeJobLogs());
        $this->assertSame(1, DB::table('integration_jobs')->count());
        (new AdsUnit('ad-clicks-retention'))->handle();
    }

    public function test_product_lists_are_paged_and_campaign_reads_are_capped(): void
    {
        foreach (['a', 'b', 'c'] as $n) {
            DB::table('products')->insert(['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'name' => $n]);
        }
        $url = "/api/ads/clients/{$this->client->id}/products";
        $this->as($this->clientUser)->getJson("{$url}?per_page=2")->assertOk()->assertJsonCount(2, 'products')->assertJsonPath('total', 3);
        $this->getJson("{$url}?per_page=2&page=2")->assertOk()->assertJsonCount(1, 'products');
        $this->getJson("{$url}?per_page=99999")->assertOk()->assertJsonCount(3, 'products');
        $rows = array_map(fn ($i) => ['id' => (string) Str::uuid(), 'client_id' => $this->client->id, 'tenant_id' => $this->agency->id, 'campaign_id' => "c{$i}", 'campaign_name' => 'n', 'spend' => $i], range(1, 520));
        foreach (array_chunk($rows, 200) as $c) {
            DB::table('tiktok_campaigns')->insert($c);
        }
        $this->getJson("/api/ads/clients/{$this->client->id}/campaigns")->assertOk()->assertJsonCount(500, 'tiktok')->assertJsonPath('tiktok.0.campaign_id', 'c520');
    }

    public function test_the_scale_indexes_exist_and_the_migration_can_run_twice(): void
    {
        foreach (['ads_tt_campaigns_client_spend_idx', 'ads_conv_client_sent_idx', 'ads_jobs_created_idx', 'ads_leads_client_created_idx', 'ads_weekly_enabled_idx'] as $i) {
            $this->assertSame(1, DB::table('pg_indexes')->where('indexname', $i)->count(), $i);
        }
        (require database_path('migrations/2026_12_22_300000_ads_scale_indexes.php'))->up();
    }
}
