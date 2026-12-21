<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use App\Modules\Studio\Models\StudioRow;
use App\Modules\Studio\WhatsAppSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

class StudioApiTest extends StudioTestCase
{
    private function as(User $u): static
    {
        Sanctum::actingAs($u);

        return $this;
    }

    private function body(array $extra = []): array
    {
        return ['agencyId' => $this->agency->id] + $extra;
    }

    private string $llmOut = '';

    private bool $faked = false;

    private function llm(string $json): void
    {
        config(['studio.anthropic_key' => 'test-key']);
        $this->llmOut = $json;
        if (! $this->faked) {
            $this->faked = true;
            Http::fake(['api.anthropic.com/*' => fn () => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $this->llmOut]]])]);
        }
    }

    private function strategyJson(): string
    {
        $cal = [];
        foreach ([1, 2, 3, 4] as $w) {
            $cal[] = ['week' => $w, 'day' => 'Mon', 'theme' => 'T1', 'format' => 'post', 'idea' => 'TEST-IDEA'];
        }

        return json_encode(['goals' => ['G'], 'audience' => 'A', 'themes' => ['T1', 'T2', 'T3'], 'postingRhythm' => 'R', 'calendar' => $cal]);
    }

    private function weekJson(int $n = 2): string
    {
        $p = ['title' => 'T', 'caption' => 'C', 'hashtags' => ['#a', 'b'], 'format' => 'image', 'headline' => 'H', 'cta' => 'Go', 'prompt' => 'a scene', 'day' => 'Mon'];

        return json_encode(['posts' => array_fill(0, $n, $p)]);
    }

    // ---- access ----

    public function test_reads_are_limited_to_agency_staff(): void
    {
        $brand = $this->mkBrand();
        $this->as($this->viewer)->getJson("/api/studio/{$this->agency->id}/brands")->assertOk()->assertJsonPath('0.id', $brand->id);
        $this->as($this->other)->getJson("/api/studio/{$this->agency->id}/brands")->assertStatus(403);
        $client = Client::create(['agency_id' => $this->agency->id, 'name' => 'C']);
        $clientLogin = $this->member($this->agency, 'client', null, $client->id);
        $this->as($clientLogin)->getJson("/api/studio/{$this->agency->id}/brands")->assertStatus(403);
        $this->as($this->viewer)->getJson("/api/studio/{$this->agency->id}/nope")->assertNotFound();
    }

    public function test_viewer_and_admin_without_clients_permission_cannot_generate(): void
    {
        $this->credits(50);
        $brand = $this->mkBrand();
        $body = $this->body(['kind' => 'image', 'quality' => 'fast', 'prompt' => 'a red apple']);
        $this->as($this->viewer)->postJson('/api/studio/generate', $body)->assertStatus(403);
        $limited = $this->member($this->agency, 'admin', ['funding']);
        $this->as($limited)->postJson('/api/studio/generate', $body)->assertStatus(403);
        $this->as($this->other)->postJson('/api/studio/generate', $body)->assertStatus(403);
        $this->assertSame(50, $this->balance());
        $this->assertSame(0, DB::table('studio_jobs')->count());
    }

    public function test_cannot_use_another_agencys_brand(): void
    {
        $this->credits(50);
        $foreign = $this->mkBrand($this->otherAgency);
        $this->as($this->owner)->postJson('/api/studio/generate', $this->body(['kind' => 'image', 'quality' => 'fast', 'prompt' => 'apple', 'brandId' => $foreign->id]))->assertNotFound();
        $this->assertSame(50, $this->balance(), 'nothing charged before the brand check');
    }

    // ---- image jobs ----

    public function test_image_job_runs_stores_asset_and_charges_once(): void
    {
        $this->credits(10);
        $r = $this->as($this->owner)->postJson('/api/studio/generate', $this->body(['kind' => 'carousel', 'quality' => 'fast', 'prompt' => 'a red apple']))->assertStatus(202);
        $job = DB::table('studio_jobs')->where('id', $r->json('jobId'))->first();
        $this->assertSame('done', $job->status); // sync queue in tests
        $this->assertSame(2 * 4, 8); // carousel/fast = 8
        $this->assertSame(2, $this->balance());
        $assets = DB::table('studio_assets')->where('job_id', $job->id)->get();
        $this->assertCount(5, $assets);
        Storage::disk('local')->assertExists($assets[0]->storage_path);
        $this->assertStringStartsWith($this->agency->id.'/', $assets[0]->storage_path);
        $this->as($this->viewer)->getJson("/api/studio/{$this->agency->id}/jobs?id={$job->id}")->assertJsonPath('0.status', 'done');
    }

    public function test_failed_job_is_refunded_and_leaves_nothing_behind(): void
    {
        $this->credits(10);
        config(['studio.image_provider.fast' => 'higgsfield']); // keys missing -> provider throws
        $this->as($this->owner)->postJson('/api/studio/generate', $this->body(['kind' => 'image', 'quality' => 'fast', 'prompt' => 'apple']))->assertStatus(202);
        $job = DB::table('studio_jobs')->first();
        $this->assertSame('failed', $job->status);
        $this->assertSame(10, $this->balance());
        $this->assertSame(0, DB::table('studio_assets')->count());
        $this->assertStringNotContainsStringIgnoringCase('higgsfield', (string) $job->error);
    }

    public function test_no_credits_is_402_and_creates_no_job(): void
    {
        $this->as($this->owner)->postJson('/api/studio/generate', $this->body(['kind' => 'image', 'quality' => 'best', 'prompt' => 'apple']))
            ->assertStatus(402)->assertJsonPath('code', 'no_credits');
        $this->assertSame(0, DB::table('studio_jobs')->count());
    }

    public function test_validation(): void
    {
        $this->as($this->owner)->postJson('/api/studio/generate', $this->body(['kind' => 'video', 'quality' => 'fast', 'prompt' => 'apple']))->assertStatus(422);
        $this->as($this->owner)->postJson('/api/studio/generate', $this->body(['kind' => 'image', 'quality' => 'fast', 'prompt' => 'a']))->assertStatus(422);
        $this->as($this->owner)->postJson('/api/studio/week', $this->body(['brandId' => 'x', 'weekStart' => '2026-02-31']))->assertStatus(400);
    }

    // ---- LLM jobs ----

    public function test_strategy_job_stores_strategy_and_a_bad_answer_refunds(): void
    {
        $this->credits(20);
        $brand = $this->mkBrand();
        $this->llm($this->strategyJson());
        $this->as($this->owner)->postJson('/api/studio/strategy', $this->body(['brandId' => $brand->id, 'businessInfo' => 'We sell test things']))->assertStatus(202);
        $this->assertSame(1, DB::table('studio_strategies')->where('brand_id', $brand->id)->count());
        $this->assertSame(10, $this->balance()); // strategy/best = 10
        Http::assertSent(fn ($req) => $req->hasHeader('x-api-key', 'test-key') && str_contains($req->url(), 'anthropic'));

        $this->llm('{"not":"a strategy"}');
        $this->as($this->owner)->postJson('/api/studio/strategy', $this->body(['brandId' => $brand->id, 'businessInfo' => 'We sell test things']))->assertStatus(202);
        $this->assertSame(1, DB::table('studio_strategies')->count());
        $this->assertSame(10, $this->balance(), 'refunded');
        $this->assertSame(1, DB::table('studio_jobs')->where('status', 'failed')->count());
    }

    public function test_llm_not_configured_is_refused_before_charging(): void
    {
        $this->credits(20);
        config(['studio.anthropic_key' => null]);
        $brand = $this->mkBrand();
        $this->as($this->owner)->postJson('/api/studio/strategy', $this->body(['brandId' => $brand->id, 'businessInfo' => 'We sell test things']))->assertStatus(409);
        $this->assertSame(20, $this->balance());
    }

    public function test_week_generates_drafts_is_idempotent_and_regenerate_replaces_untouched_drafts(): void
    {
        $this->credits(20);
        $brand = $this->mkBrand();
        DB::table('studio_settings')->insert(['agency_id' => $this->agency->id, 'reviewed' => false, 'review_sample_pct' => 0]); // no random review sampling
        $this->llm($this->weekJson(2));
        $body = $this->body(['brandId' => $brand->id, 'weekStart' => '2026-12-28']);
        $this->as($this->owner)->postJson('/api/studio/week', $body)->assertStatus(202);
        $posts = DB::table('studio_posts')->where('brand_id', $brand->id)->get();
        $this->assertCount(2, $posts);
        $this->assertSame(['a', 'b'], json_decode($posts[0]->hashtags, true));
        $this->assertSame(1, DB::table('studio_post_events')->where('post_id', $posts[0]->id)->count()); // 'created'
        $this->assertSame(15, $this->balance()); // strategy/fast = 5

        $this->as($this->owner)->postJson('/api/studio/week', $body)->assertOk()->assertJsonPath('existing', true);
        $this->assertSame(15, $this->balance(), 'no second charge');

        DB::table('studio_posts')->where('id', $posts[0]->id)->update(['status' => 'approved']);
        $this->as($this->owner)->postJson('/api/studio/week', $body + ['regenerate' => true])->assertStatus(202);
        $this->assertSame(1, DB::table('studio_posts')->where('id', $posts[0]->id)->count(), 'approved post stays');
        $this->assertSame(0, DB::table('studio_posts')->where('id', $posts[1]->id)->count(), 'untouched draft replaced');
        $this->assertSame(3, DB::table('studio_posts')->where('brand_id', $brand->id)->count());
    }

    public function test_video_and_brand_ai(): void
    {
        $this->credits(200);
        $brand = $this->mkBrand();
        $scene = ['durationSec' => 4, 'visualPrompt' => 'a street', 'textLines' => ['Hi'], 'voiceover' => 'hello there', 'transition' => 'fade'];
        $this->llm(json_encode(['title' => 'TEST', 'scenes' => [$scene, $scene]]));
        $this->as($this->owner)->postJson('/api/studio/video', $this->body(['brandId' => $brand->id, 'quality' => 'fast', 'brief' => 'a short clip', 'durationSec' => 8]))->assertStatus(202);
        $out = json_decode(DB::table('studio_jobs')->where('kind', 'video')->value('output'), true);
        $this->assertTrue($out['needs_render']);
        $this->assertStringContainsString('No text', $out['storyboard']['scenes'][0]['visualPrompt']);

        $d = fn ($font) => ['name' => 'Warm', 'colors' => ['#ffffff', '#111111', '#222222', '#333333'], 'text' => '#fefefe', 'headingFont' => $font, 'bodyFont' => 'Inter', 'tone' => 'Kind', 'headlines' => ['a', 'b', 'c']];
        $this->llm(json_encode(['directions' => [$d('Cairo'), $d('Cairo'), $d('Cairo')]]));
        $this->as($this->owner)->postJson('/api/studio/brand-ai', $this->body(['action' => 'directions', 'category' => 'cafe', 'description' => 'coffee', 'vibe' => 'warm']))->assertStatus(202);
        $o = json_decode(DB::table('studio_jobs')->where('input->task', 'directions')->value('output'), true);
        $this->assertSame('#111111', $o['directions'][0]['palette']['text'], 'unreadable text colour is repaired');

        $this->as($this->owner)->postJson('/api/studio/brand-ai', $this->body(['action' => 'read-guideline', 'brandId' => $brand->id, 'path' => "other/{$brand->id}.pdf"]))->assertStatus(400);
        $before = $this->balance();
        $this->llm(json_encode(['directions' => [$d('Comic Sans'), $d('Cairo'), $d('Cairo')]]));
        $this->as($this->owner)->postJson('/api/studio/brand-ai', $this->body(['action' => 'directions', 'category' => 'cafe', 'description' => 'coffee', 'vibe' => 'warm']))->assertStatus(202);
        $this->assertSame($before, $this->balance(), 'font outside the allow-list fails the job and refunds');
    }

    public function test_ugc_needs_a_live_consent_for_a_character(): void
    {
        $this->credits(500);
        $brand = $this->mkBrand();
        $consent = $this->as($this->viewer)->postJson("/api/studio/{$this->agency->id}/consents", ['subject_name' => 'TEST-PERSON', 'relation' => 'owner', 'consent_text_version' => 'v1'])->assertCreated()->json();
        $char = $this->as($this->viewer)->postJson("/api/studio/{$this->agency->id}/characters", ['name' => 'C', 'consent_id' => $consent['id']])->assertCreated()->json();
        $body = $this->body(['brandId' => $brand->id, 'productInfo' => 'A test product for the test shop', 'dialect' => 'english', 'quality' => 'fast', 'durationSec' => 15, 'characterId' => $char['id']]);
        $words = implode(' ', array_fill(0, 12, 'friendly'));
        $this->llm(json_encode(['hook' => "Meet our test product $words", 'body' => "It is simple to use and nice to have $words", 'cta' => 'Visit the shop today']));
        $this->as($this->owner)->postJson('/api/studio/ugc', $body)->assertStatus(202);
        $out = json_decode(DB::table('studio_jobs')->where('kind', 'ugc')->value('output'), true);
        $this->assertTrue($out['ai_generated']);
        $this->assertSame(1, $this->as($this->viewer)->postJson("/api/studio/{$this->agency->id}/consents/{$consent['id']}/revoke")->assertOk()->json('revoked') ? 1 : 0);
        $this->as($this->viewer)->postJson("/api/studio/{$this->agency->id}/consents/{$consent['id']}/revoke")->assertJsonPath('revoked', false);
        $before = $this->balance();
        $this->as($this->owner)->postJson('/api/studio/ugc', $body)->assertStatus(403);
        $this->assertSame($before, $this->balance());
        $this->as($this->viewer)->postJson("/api/studio/{$this->agency->id}/characters", ['name' => 'C2', 'consent_id' => $consent['id']])->assertStatus(403);
        $this->assertSame('v1', DB::table('studio_consents')->value('consent_text_version'));
    }

    // ---- posts ----

    public function test_post_status_rules_and_audit(): void
    {
        $post = $this->mkPost();
        $url = "/api/studio/{$this->agency->id}/posts/{$post->id}/status";
        $this->as($this->viewer)->postJson($url, ['status' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
        $this->as($this->viewer)->postJson($url, ['status' => 'posted'])->assertStatus(409);
        $this->as($this->viewer)->postJson($url, ['status' => 'bogus'])->assertStatus(400);
        $this->as($this->other)->postJson($url, ['status' => 'draft'])->assertStatus(403);
        $this->assertSame(['created', null], [DB::table('studio_post_events')->orderBy('created_at')->value('note'), null]);
        $this->assertSame(2, DB::table('studio_post_events')->where('post_id', $post->id)->count());
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('studio_post_events')->where('post_id', $post->id)->delete(); // append-only
    }

    public function test_posts_of_another_agency_are_not_reachable(): void
    {
        $foreign = $this->mkPost($this->otherAgency);
        $this->as($this->owner)->postJson("/api/studio/{$this->agency->id}/posts/{$foreign->id}/status", ['status' => 'approved'])->assertNotFound();
        $this->as($this->owner)->patchJson("/api/studio/{$this->agency->id}/posts/{$foreign->id}", ['caption' => 'x'])->assertNotFound();
        $this->as($this->owner)->postJson("/api/studio/{$this->agency->id}/metrics", ['postId' => $foreign->id, 'likes' => 3])->assertNotFound();
        $this->as($this->owner)->postJson("/api/studio/{$this->agency->id}/promotions", ['postId' => $foreign->id, 'platform' => 'meta', 'daily_budget_usd' => 5, 'days' => 3, 'objective' => 'traffic'])->assertNotFound();
    }

    public function test_edit_only_while_unpublished_and_assets_belong_to_the_agency(): void
    {
        $post = $this->mkPost();
        $base = "/api/studio/{$this->agency->id}/posts/{$post->id}";
        $this->as($this->viewer)->patchJson($base, ['caption' => 'New', 'hashtags' => ['x']])->assertOk()->assertJsonPath('caption', 'New');
        $asset = $this->as($this->owner)->postJson("/api/studio/{$this->agency->id}/assets", ['path' => "{$this->agency->id}/a.png", 'kind' => 'image'])->assertCreated()->json();
        $this->as($this->owner)->postJson("/api/studio/{$this->agency->id}/assets", ['path' => "{$this->otherAgency->id}/a.png", 'kind' => 'image'])->assertStatus(400);
        $this->as($this->owner)->postJson("/api/studio/{$this->agency->id}/assets", ['path' => "{$this->agency->id}/../x.png", 'kind' => 'image'])->assertStatus(400);
        $this->as($this->viewer)->putJson("$base/assets", ['assetIds' => [$asset['id']]])->assertStatus(403);
        $this->as($this->owner)->putJson("$base/assets", ['assetIds' => [$asset['id']]])->assertOk();
        $foreignAsset = StudioRow::t('studio_assets')->create(['agency_id' => $this->otherAgency->id, 'kind' => 'image', 'storage_path' => 'x/y.png', 'created_at' => now()]);
        $this->as($this->owner)->putJson("$base/assets", ['assetIds' => [$foreignAsset->id]])->assertNotFound();
        DB::table('studio_posts')->where('id', $post->id)->update(['status' => 'scheduled']);
        $this->as($this->viewer)->patchJson($base, ['caption' => 'Late'])->assertStatus(409);
    }

    // ---- reviews ----

    public function test_staff_review_queue(): void
    {
        $post = $this->mkPost();
        DB::table('studio_settings')->insert(['agency_id' => $this->agency->id, 'reviewed' => true, 'review_sample_pct' => 0]);
        $id = \App\Modules\Studio\Reviews::queue($post->id);
        $this->assertNotNull($id);
        $this->assertSame($id, \App\Modules\Studio\Reviews::queue($post->id), 'idempotent');
        $this->assertSame('in_review', DB::table('studio_posts')->where('id', $post->id)->value('status'));

        $this->as($this->owner)->postJson("/api/studio/admin/reviews/$id/decide", ['decision' => 'approved'])->assertStatus(403);
        $admin = $this->platformAdmin();
        $this->as($admin)->postJson("/api/studio/admin/reviews/$id/decide", ['decision' => 'changes_requested'])->assertStatus(400)->assertJsonPath('code', 'note_required');
        $this->as($admin)->postJson("/api/studio/admin/reviews/$id/decide", ['decision' => 'changes_requested', 'note' => 'fix the headline'])->assertOk();
        $this->as($admin)->postJson("/api/studio/admin/reviews/$id/decide", ['decision' => 'approved'])->assertStatus(409);
        $this->assertSame('draft', DB::table('studio_posts')->where('id', $post->id)->value('status'));
        $this->as($this->viewer)->getJson("/api/studio/{$this->agency->id}/reviews")->assertJsonPath('0.note', 'fix the headline');
        $this->assertSame(['queued', 'changes_requested'], DB::table('studio_review_audit')->orderBy('created_at')->pluck('action')->all());

        $unreviewed = $this->mkPost($this->otherAgency);
        DB::table('studio_settings')->insert(['agency_id' => $this->otherAgency->id, 'reviewed' => false, 'review_sample_pct' => 0]);
        $this->assertNull(\App\Modules\Studio\Reviews::queue($unreviewed->id), 'sample 0% never queues');
    }

    // ---- accounts: tokens never leave ----

    public function test_social_account_token_is_sealed_and_never_returned(): void
    {
        $acct = StudioRow::t('studio_social_accounts')->create(['agency_id' => $this->agency->id, 'platform' => 'instagram', 'external_id' => 'ext', 'token_encrypted' => 'secret-token', 'connected_at' => now()]);
        $this->assertNotSame('secret-token', DB::table('studio_social_accounts')->value('token_encrypted'));
        $res = $this->as($this->viewer)->getJson("/api/studio/{$this->agency->id}/social-accounts")->assertOk();
        $this->assertStringNotContainsString('token', $res->getContent());
        $this->as($this->other)->deleteJson("/api/studio/{$this->otherAgency->id}/social-accounts/{$acct->id}")->assertNotFound();
        $this->as($this->viewer)->deleteJson("/api/studio/{$this->agency->id}/social-accounts/{$acct->id}")->assertOk();
        $row = DB::table('studio_social_accounts')->first();
        $this->assertSame(['revoked', null], [$row->status, $row->token_encrypted]);
        $this->as($this->owner)->postJson('/api/studio/connect', $this->body(['action' => 'start', 'platform' => 'instagram']))->assertOk()->assertJsonPath('configured', false);
    }

    // ---- promotions ----

    public function test_promotion_flow_and_permissions(): void
    {
        $post = $this->mkPost();
        $url = "/api/studio/{$this->agency->id}/promotions";
        $this->as($this->viewer)->postJson($url, ['postId' => $post->id, 'platform' => 'meta', 'daily_budget_usd' => 5000, 'days' => 3, 'objective' => 'traffic'])->assertStatus(422);
        $id = $this->as($this->viewer)->postJson($url, ['postId' => $post->id, 'platform' => 'meta', 'daily_budget_usd' => 5, 'days' => 3, 'objective' => 'traffic'])->assertCreated()->json('id');
        $this->assertSame('requested', DB::table('studio_promotions')->value('status'));

        $this->as($this->viewer)->postJson("$url/$id/approve")->assertStatus(403);
        $noCampaigns = $this->member($this->agency, 'admin', ['clients']);
        $this->as($noCampaigns)->postJson("$url/$id/approve")->assertStatus(403);
        $this->as($this->other)->postJson("$url/$id/approve")->assertStatus(403);
        $this->as($this->owner)->postJson('/api/studio/launch', $this->body(['promotionId' => $id]))->assertStatus(409); // not approved yet
        $this->as($this->owner)->postJson("$url/$id/approve")->assertOk();
        $this->as($this->owner)->postJson("$url/$id/approve")->assertStatus(409);

        // no Meta ad account connected: the launch fails cleanly and the row says why
        $this->as($this->owner)->postJson('/api/studio/launch', $this->body(['promotionId' => $id]))->assertStatus(400);
        $this->assertSame('failed', DB::table('studio_promotions')->value('status'));
        $this->as($this->viewer)->postJson("$url/$id/cancel")->assertOk();
        $this->as($this->viewer)->postJson("$url/$id/cancel")->assertStatus(409);
    }

    // ---- whatsapp ----

    private function signed(array $payload, ?string $secret = 'whsec', ?int $ts = null): array
    {
        $raw = json_encode($payload);
        $ts ??= time();

        return [$raw, ['x-studio-timestamp' => (string) $ts, 'x-studio-signature' => 'sha256='.hash_hmac('sha256', "$ts.$raw", $secret)]];
    }

    private function reply(array $payload, array $headers): \Illuminate\Testing\TestResponse
    {
        return $this->call('POST', '/api/studio/whatsapp/reply', [], [], [], $this->transformHeadersToServerVars($headers) + ['CONTENT_TYPE' => 'application/json'], json_encode($payload));
    }

    public function test_whatsapp_build_and_signed_reply(): void
    {
        config(['studio.whatsapp_secret' => 'whsec']);
        WhatsAppSender::$sent = [];
        $p1 = $this->mkPost();
        $p2 = $this->mkPost();
        $body = $this->body(['weekStart' => '2026-12-21', 'phone' => '+96171123456']);
        $this->as($this->viewer)->postJson('/api/studio/whatsapp', $body)->assertStatus(409)->assertJsonPath('code', 'no_opt_in');
        $this->as($this->other)->postJson('/api/studio/whatsapp', $body)->assertStatus(403);
        DB::table('studio_whatsapp_opt_ins')->insert(['agency_id' => $this->agency->id, 'phone_e164' => '+96171123456']);
        $this->as($this->viewer)->postJson('/api/studio/whatsapp', $body)->assertOk()->assertJsonPath('count', 2);
        $this->assertCount(1, WhatsAppSender::$sent);
        $this->assertSame('sent', DB::table('studio_whatsapp_batches')->value('status'));
        $items = json_decode(DB::table('studio_whatsapp_batches')->value('items'), true);

        [$raw, $h] = $this->signed(['from' => '+96171123456', 'text' => '1 ok 2 skip'], 'wrong-secret');
        $this->reply(['from' => '+96171123456', 'text' => '1 ok 2 skip'], $h)->assertStatus(401);
        [$raw, $h] = $this->signed(['from' => '+96171123456', 'text' => '1 ok 2 skip'], 'whsec', time() - 4000);
        $this->reply(['from' => '+96171123456', 'text' => '1 ok 2 skip'], $h)->assertStatus(401); // replayed
        $this->assertSame(['draft', 'draft'], DB::table('studio_posts')->orderBy('id')->pluck('status')->all());

        // a half-understood reply changes nothing
        [$raw, $h] = $this->signed(['from' => '+96171123456', 'text' => '1 ok banana']);
        $this->reply(['from' => '+96171123456', 'text' => '1 ok banana'], $h)->assertOk()->assertJsonPath('understood', false);
        $this->assertSame(['draft', 'draft'], DB::table('studio_posts')->orderBy('id')->pluck('status')->all());

        [$raw, $h] = $this->signed(['from' => '+96171123456', 'text' => '1 ok 2 skip']);
        $this->reply(['from' => '+96171123456', 'text' => '1 ok 2 skip'], $h)->assertOk()->assertJsonPath('approved', 1);
        $this->assertSame('approved', DB::table('studio_posts')->where('id', $items[0]['post_id'])->value('status'));
        $this->assertSame('skipped', DB::table('studio_posts')->where('id', $items[1]['post_id'])->value('status'));
        $this->assertSame('replied', DB::table('studio_whatsapp_batches')->value('status'));

        [$raw, $h] = $this->signed(['from' => '+96171123456', 'text' => 'STOP']);
        $this->reply(['from' => '+96171123456', 'text' => 'STOP'], $h)->assertJsonPath('optedOut', true);
        $this->assertNotNull(DB::table('studio_whatsapp_opt_ins')->value('opted_out_at'));
        $this->as($this->viewer)->postJson('/api/studio/whatsapp', $body)->assertStatus(409);
    }

    // ---- admin ----

    public function test_admin_grant_usage_and_files(): void
    {
        $this->as($this->owner)->postJson('/api/studio/admin/grant', ['agencyId' => $this->agency->id, 'amount' => 5, 'reason' => 'purchase'])->assertStatus(403);
        $this->as($this->owner)->getJson('/api/studio/admin/usage?from=2026-12-01&to=2026-12-31')->assertStatus(403);
        $admin = $this->platformAdmin();
        $this->as($admin)->postJson('/api/studio/admin/grant', ['agencyId' => $this->agency->id, 'amount' => 5, 'reason' => 'purchase'])->assertOk()->assertJsonPath('balance', 5);
        $this->as($admin)->postJson('/api/studio/admin/grant', ['agencyId' => $this->agency->id, 'amount' => -5, 'reason' => 'purchase'])->assertStatus(400);
        $this->as($this->owner)->postJson('/api/studio/generate', $this->body(['kind' => 'image', 'quality' => 'fast', 'prompt' => 'apple']))->assertStatus(202);
        $rows = $this->as($admin)->getJson('/api/studio/admin/usage?from=2026-01-01&to=2026-12-31')->assertOk()->json();
        $this->assertSame($this->agency->id, $rows[0]['agency_id']);
        $this->assertSame(2, $rows[0]['credits_used']);
        $this->assertSame(1, $rows[0]['jobs']['image']['done']);
        $this->as($admin)->getJson("/api/studio/{$this->agency->id}/balance")->assertOk()->assertJsonPath('balance', 3);
    }

    public function test_brand_files_are_scoped_to_the_agency(): void
    {
        $file = \Illuminate\Http\UploadedFile::fake()->create('logo.png', 10, 'image/png');
        $path = $this->as($this->viewer)->post("/api/studio/{$this->agency->id}/files", ['file' => $file], ['Accept' => 'application/json'])->assertCreated()->json('path');
        $this->assertStringStartsWith($this->agency->id.'/', $path);
        $this->as($this->viewer)->get("/api/studio/{$this->agency->id}/files?path=".urlencode($path))->assertOk();
        $this->as($this->other)->get("/api/studio/{$this->agency->id}/files?path=".urlencode($path))->assertStatus(403);
        $this->as($this->other)->get("/api/studio/{$this->otherAgency->id}/files?path=".urlencode($path))->assertNotFound();
        $bad = \Illuminate\Http\UploadedFile::fake()->create('x.exe', 10);
        $this->as($this->viewer)->post("/api/studio/{$this->agency->id}/files", ['file' => $bad], ['Accept' => 'application/json'])->assertStatus(400);
    }

    public function test_brand_crud_validation(): void
    {
        $r = $this->as($this->viewer)->postJson("/api/studio/{$this->agency->id}/brands", ['name' => 'B1', 'colors' => ['#fff']])->assertCreated();
        $this->as($this->viewer)->postJson("/api/studio/{$this->agency->id}/brands", ['name' => ''])->assertStatus(422);
        $this->as($this->viewer)->patchJson("/api/studio/{$this->agency->id}/brands/{$r->json('id')}", ['status' => 'ready', 'agency_id' => $this->otherAgency->id])->assertOk();
        $this->assertSame($this->agency->id, DB::table('studio_brands')->value('agency_id'), 'agency_id cannot be changed');
        $this->as($this->other)->patchJson("/api/studio/{$this->otherAgency->id}/brands/{$r->json('id')}", ['name' => 'x'])->assertNotFound();
    }
}


