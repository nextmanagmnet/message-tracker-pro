<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

// Launch success paths + the Phase 2 read/sign endpoints. Every HTTP call is faked; nothing leaves the machine.
class StudioLaunchTest extends StudioTestCase
{
    private function as(User $u): static
    {
        Sanctum::actingAs($u);

        return $this;
    }

    /** Approved post with one approved asset of $kind, plus an approved promotion on $platform. */
    private function promo(string $platform, string $kind, float $budget, array $audience = []): string
    {
        $path = "{$this->agency->id}/TEST-asset.".($kind === 'video' ? 'mp4' : 'png');
        Storage::disk('local')->put($path, 'x');
        $assetId = (string) Str::uuid();
        DB::table('studio_assets')->insert(['id' => $assetId, 'agency_id' => $this->agency->id, 'kind' => $kind, 'storage_path' => $path, 'approved' => true]);
        $post = $this->mkPost(null, ['asset_ids' => [$assetId], 'caption' => 'TEST caption']);
        $id = (string) Str::uuid();
        DB::table('studio_promotions')->insert(['id' => $id, 'agency_id' => $this->agency->id, 'post_id' => $post->id, 'platform' => $platform,
            'daily_budget_usd' => $budget, 'days' => 3, 'objective' => 'traffic', 'audience' => json_encode($audience), 'status' => 'approved']);

        return $id;
    }

    public function test_meta_launch_success_creates_paused_then_activates(): void
    {
        $client = Client::create(['agency_id' => $this->agency->id, 'name' => 'C']);
        DB::table('meta_accounts')->insert(['id' => (string) Str::uuid(), 'client_id' => $client->id, 'ad_account_id' => '123', 'ads_token' => \Illuminate\Support\Facades\Crypt::encryptString('TEST-TOKEN')]);
        $n = 0;
        Http::fake(['graph.facebook.com/*' => function ($req) use (&$n) {
            $this->assertSame('Bearer TEST-TOKEN', $req->header('Authorization')[0]);

            return Http::response(str_contains($req->url(), '/act_123/') ? ['id' => 'meta-'.(++$n)] : ['success' => true]);
        }]);
        $id = $this->promo('meta', 'image', 10, ['page_id' => 'TEST-PAGE']);

        $this->as($this->owner)->postJson('/api/studio/launch', ['agencyId' => $this->agency->id, 'promotionId' => $id])
            ->assertOk()->assertJson(['status' => 'launched', 'externalCampaignId' => 'meta-1']);
        $row = DB::table('studio_promotions')->find($id);
        $this->assertSame('launched', $row->status);
        $this->assertSame('meta-1', $row->external_campaign_id);
        Http::assertSentCount(7); // campaign, ad set, creative, ad, then 3 activations
        $this->assertSame('PAUSED', Http::recorded()[0][0]['status']);
        $this->assertSame('ACTIVE', Http::recorded()[6][0]['status']);

        // already launched: cannot launch twice
        $this->as($this->owner)->postJson('/api/studio/launch', ['agencyId' => $this->agency->id, 'promotionId' => $id])->assertStatus(409);
        Http::assertSentCount(7);
    }

    public function test_meta_failure_marks_promotion_failed_without_leaking_token(): void
    {
        $client = Client::create(['agency_id' => $this->agency->id, 'name' => 'C']);
        DB::table('meta_accounts')->insert(['id' => (string) Str::uuid(), 'client_id' => $client->id, 'ad_account_id' => 'act_9', 'ads_token' => \Illuminate\Support\Facades\Crypt::encryptString('TEST-TOKEN')]);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid parameter']], 400)]);
        $id = $this->promo('meta', 'image', 10, ['page_id' => 'TEST-PAGE']);

        $res = $this->as($this->owner)->postJson('/api/studio/launch', ['agencyId' => $this->agency->id, 'promotionId' => $id])->assertStatus(400);
        $this->assertStringNotContainsString('TEST-TOKEN', $res->getContent());
        $this->assertSame('failed', DB::table('studio_promotions')->find($id)->status);
    }

    public function test_tiktok_launch_hands_off_to_a_draft_launch(): void
    {
        Http::fake();
        $client = Client::create(['agency_id' => $this->agency->id, 'name' => 'C']);
        DB::table('tiktok_accounts')->insert(['id' => (string) Str::uuid(), 'client_id' => $client->id, 'advertiser_id' => 'TEST-ADV', 'access_token' => 'TEST-TT']);
        $id = $this->promo('tiktok', 'video', 25);

        $res = $this->as($this->owner)->postJson('/api/studio/launch', ['agencyId' => $this->agency->id, 'promotionId' => $id])->assertOk()->assertJson(['handoff' => 'launcher']);
        $launch = DB::table('ad_launches')->find($res->json('launchId'));
        $this->assertSame('draft', $launch->status);
        $this->assertSame($client->id, $launch->client_id);
        $this->assertSame($id, json_decode($launch->params)->promotionId);
        $promo = DB::table('studio_promotions')->find($id);
        $this->assertSame('approved', $promo->status);
        $this->assertSame($launch->id, $promo->launch_id);
        Http::assertNothingSent();

        // repeating reuses the same launch row
        $this->as($this->owner)->postJson('/api/studio/launch', ['agencyId' => $this->agency->id, 'promotionId' => $id])->assertOk()->assertJson(['launchId' => $launch->id]);
        $this->assertSame(1, DB::table('ad_launches')->count());
    }

    public function test_tiktok_below_minimum_budget_fails(): void
    {
        $id = $this->promo('tiktok', 'video', 5);
        Client::create(['agency_id' => $this->agency->id, 'name' => 'C']);
        $this->as($this->owner)->postJson('/api/studio/launch', ['agencyId' => $this->agency->id, 'promotionId' => $id])->assertStatus(400);
        $this->assertSame('failed', DB::table('studio_promotions')->find($id)->status);
    }

    // ---- signed URLs ----

    public function test_signed_url_is_member_only_and_works_without_a_token(): void
    {
        $path = "{$this->agency->id}/TEST-a.png";
        Storage::disk('local')->put($path, 'PNGDATA');
        $this->as($this->other)->postJson('/api/studio/signed-url', ['path' => $path])->assertStatus(403);
        $this->as($this->viewer)->postJson('/api/studio/signed-url', ['path' => "{$this->agency->id}/missing.png"])->assertNotFound();

        $url = $this->as($this->viewer)->postJson('/api/studio/signed-url', ['path' => $path, 'download' => 'a.png'])->assertOk()->json('url');
        $this->app['auth']->forgetGuards();
        $res = $this->get($url)->assertOk();
        $this->assertStringContainsString('attachment', (string) $res->headers->get('Content-Disposition'));
        $this->get(preg_replace('/signature=[^&]+/', 'signature=bad', $url))->assertStatus(403);
    }

    // ---- admin and agency reads ----

    public function test_review_queue_and_overview_are_platform_admin_only(): void
    {
        $post = $this->mkPost();
        DB::table('studio_reviews')->insert(['agency_id' => $this->agency->id, 'post_id' => $post->id]);
        $this->credits(7);
        $this->as($this->owner)->getJson('/api/studio/admin/review-queue')->assertStatus(403);
        $this->as($this->owner)->getJson('/api/studio/admin/overview')->assertStatus(403);

        $admin = $this->platformAdmin();
        $q = $this->as($admin)->getJson('/api/studio/admin/review-queue')->assertOk();
        $this->assertCount(1, $q->json('reviews'));
        $this->assertSame($post->id, $q->json('posts.0.id'));
        $this->assertSame('A', $q->json('agencies.0.name'));
        $o = $this->as($admin)->getJson('/api/studio/admin/overview')->assertOk();
        $this->assertSame(7, $o->json('balances.0.balance'));
    }

    public function test_leads_and_campaign_metrics_are_scoped_to_the_agency(): void
    {
        $mine = Client::create(['agency_id' => $this->agency->id, 'name' => 'Mine']);
        $theirs = Client::create(['agency_id' => $this->otherAgency->id, 'name' => 'Theirs']);
        foreach ([$mine, $theirs] as $c) {
            DB::table('tiktok_campaigns')->insert(['id' => (string) Str::uuid(), 'client_id' => $c->id, 'campaign_id' => 'TEST-'.$c->name, 'campaign_name' => $c->name, 'spend' => 5]);
        }
        $m = $this->as($this->viewer)->getJson("/api/studio/{$this->agency->id}/campaign-metrics")->assertOk();
        $this->assertCount(1, $m->json('tiktok'));
        $this->assertSame('Mine', $m->json('tiktok.0.campaign_name'));
        $this->as($this->other)->getJson("/api/studio/{$this->agency->id}/campaign-metrics")->assertStatus(403);
        $this->as($this->viewer)->getJson("/api/studio/{$this->agency->id}/leads")->assertOk()->assertJson([]);
        $this->as($this->other)->getJson("/api/studio/{$this->agency->id}/leads")->assertStatus(403);
    }

    public function test_asset_paging_post_by_asset_and_provider_cost_delete(): void
    {
        $path = "{$this->agency->id}/TEST-p.png";
        $assetId = (string) Str::uuid();
        DB::table('studio_assets')->insert(['id' => $assetId, 'agency_id' => $this->agency->id, 'kind' => 'image', 'storage_path' => $path, 'created_at' => '2026-12-01 10:00:00+00']);
        $post = $this->mkPost(null, ['asset_ids' => [$assetId]]);
        $this->as($this->viewer)->getJson("/api/studio/{$this->agency->id}/assets?from=2026-12-01T00:00:00Z&to=2026-12-02T00:00:00Z")->assertOk()->assertJsonCount(1);
        $this->as($this->viewer)->getJson("/api/studio/{$this->agency->id}/assets?to=2026-12-01T00:00:00Z")->assertOk()->assertJsonCount(0);
        $this->as($this->viewer)->getJson("/api/studio/{$this->agency->id}/posts?asset=$assetId")->assertOk()->assertJsonPath('0.id', $post->id);
        $this->as($this->viewer)->getJson("/api/studio/{$this->agency->id}/posts?from=2026-12-21&to=2026-12-21")->assertOk()->assertJsonCount(1);

        $admin = $this->platformAdmin();
        $c = ['kind' => 'image', 'quality' => 'fast', 'provider' => 'TEST-P', 'unit' => 'img', 'unit_cost_usd' => 0.1];
        $this->as($admin)->putJson('/api/studio/admin/provider-costs', $c)->assertOk();
        $this->as($this->owner)->deleteJson('/api/studio/admin/provider-costs?kind=image&quality=fast&provider=TEST-P')->assertStatus(403);
        $this->as($admin)->deleteJson('/api/studio/admin/provider-costs?kind=image&quality=fast&provider=TEST-P')->assertOk();
        $this->assertSame(0, DB::table('studio_provider_costs')->count());
    }
}
