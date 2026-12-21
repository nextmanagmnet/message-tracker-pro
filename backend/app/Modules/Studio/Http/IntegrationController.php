<?php

namespace App\Modules\Studio\Http;

use App\Modules\Studio\Access;
use App\Modules\Studio\Meta;
use App\Modules\Studio\Models\StudioRow;
use App\Modules\Studio\Posts;
use App\Modules\Studio\StudioException;
use App\Modules\Studio\WhatsApp;
use App\Modules\Studio\WhatsAppSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

// studio-launch, studio-connect, studio-whatsapp and the brand-file bucket.
class IntegrationController
{
    // ---- studio-launch ----

    /** Launches an APPROVED promotion (the approval click already happened). No credits are charged here. */
    public function launch(Request $r): JsonResponse
    {
        $agency = Access::requireManage($r->user(), $r->input('agencyId'), 'campaigns');
        $id = $r->input('promotionId');
        if (! is_string($id) || $id === '') {
            return response()->json(['error' => 'promotionId is required'], 400);
        }
        $promo = DB::table('studio_promotions')->where(['id' => $id, 'agency_id' => $agency])->first();
        if (! $promo) {
            return response()->json(['error' => 'Promotion not found'], 404);
        }
        if (! in_array($promo->status, ['approved', 'failed'], true)) {
            return response()->json(['error' => 'Approve this promotion first'], 409);
        }
        $cap = (float) (env('LAUNCH_MAX_DAILY_BUDGET') ?: 0) ?: Meta::MAX_DAILY_BUDGET;
        if ($problem = Meta::budgetProblem((float) $promo->daily_budget_usd, $promo->days, $promo->platform === 'meta' ? Meta::MAX_DAILY_BUDGET : $cap)) {
            return response()->json(['error' => $problem], 400);
        }
        // Claim it so a double click cannot launch twice.
        if (DB::table('studio_promotions')->where('id', $id)->whereIn('status', ['approved', 'failed'])->update(['status' => 'launching', 'error' => null]) !== 1) {
            return response()->json(['error' => 'This promotion is already being launched'], 409);
        }
        try {
            $post = DB::table('studio_posts')->where(['id' => $promo->post_id, 'agency_id' => $agency])->first() ?? throw new \RuntimeException('The post for this promotion was not found');
            $assetIds = json_decode($post->asset_ids, true) ?: [];
            $want = $promo->platform === 'tiktok' ? 'video' : 'image';
            $asset = DB::table('studio_assets')->whereIn('id', $assetIds)->where(['agency_id' => $agency, 'approved' => true, 'kind' => $want])->first()
                ?? throw new \RuntimeException($promo->platform === 'tiktok' ? 'TikTok ads need an approved video on this post' : 'Approve a picture on this post before promoting it');
            $clients = DB::table('clients')->where('agency_id', $agency)->pluck('id');
            if ($clients->isEmpty()) {
                throw new \RuntimeException('No client is set up for this account yet');
            }
            $audience = json_decode($promo->audience, true) ?: [];

            if ($promo->platform === 'meta') {
                // meta_accounts belongs to the ads module; until it exists here there is no ad account to launch on.
                $acct = Schema::hasTable('meta_accounts') ? DB::table('meta_accounts')->whereIn('client_id', $clients)->whereNotNull('ads_token')->first(['ad_account_id', 'ads_token']) : null;
                $token = $acct ? self::token($acct->ads_token) : null;
                $ids = Meta::createPaused($acct->ad_account_id ?? null, $token, [
                    'name' => 'Studio '.mb_substr($post->title ?: $post->id, 0, 60), 'objective' => $promo->objective, 'dailyBudgetUsd' => (float) $promo->daily_budget_usd, 'days' => $promo->days,
                    'audience' => $audience, 'imageUrl' => URL::temporarySignedRoute('studio.file', now()->addHour(), ['path' => $asset->storage_path]),
                    'message' => mb_substr((string) $post->caption, 0, 2000), 'headline' => mb_substr((string) $post->headline, 0, 100),
                    'pageId' => (string) ($audience['page_id'] ?? config('studio.meta_default_page_id') ?? ''), // ponytail: no Page picker yet
                ]);
                Meta::activate($token, $ids);
                DB::table('studio_promotions')->where('id', $id)->update(['status' => 'launched', 'external_campaign_id' => $ids['campaignId'], 'launched_at' => now(), 'error' => null]);

                return response()->json(['promotionId' => $id, 'status' => 'launched', 'externalCampaignId' => $ids['campaignId']]);
            }
            // TikTok: hand off to the existing launcher (ad_launches draft). Nothing is spent from here.
            if ((float) $promo->daily_budget_usd < 20) { // ponytail: tiktokAds MIN_DAILY_BUDGET is not ported; 20 until that module lands
                throw new \RuntimeException('TikTok needs at least 20 dollars a day');
            }
            $tt = Schema::hasTable('tiktok_accounts') && Schema::hasTable('ad_launches') ? DB::table('tiktok_accounts')->whereIn('client_id', $clients)->first(['client_id']) : null;
            if (! $tt) {
                throw new \RuntimeException('Connect a TikTok ad account first');
            }
            $launchId = $promo->launch_id ?? (string) Str::uuid();
            DB::table('ad_launches')->updateOrInsert(['id' => $launchId], ['client_id' => $tt->client_id, 'created_by' => $r->user()->id, 'status' => 'draft', 'updated_at' => now(),
                'params' => json_encode(['source' => 'studio', 'promotionId' => $id, 'postId' => $post->id, 'assetId' => $asset->id, 'dailyBudget' => (float) $promo->daily_budget_usd, 'days' => $promo->days, 'audience' => $audience])]);
            DB::table('studio_promotions')->where('id', $id)->update(['status' => 'approved', 'launch_id' => $launchId, 'error' => null]);

            return response()->json(['promotionId' => $id, 'handoff' => 'launcher', 'launchId' => $launchId]);
        } catch (Throwable $e) {
            $msg = mb_substr($e->getMessage(), 0, 500); // our own, token-free messages only
            DB::table('studio_promotions')->where('id', $id)->update(['status' => 'failed', 'error' => $msg]);

            return response()->json(['error' => $msg], $e instanceof \RuntimeException ? 400 : 502);
        }
    }

    private static function token(string $stored): string
    {
        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            return $stored;
        }
    }

    // ---- studio-connect ----

    /** start/callback wait for the platform apps to be approved (same as Supabase); disconnect works. */
    public function connect(Request $r): JsonResponse
    {
        $agency = Access::requireManage($r->user(), $r->input('agencyId'));
        $platform = $r->input('platform');
        if (! in_array($platform, ['instagram', 'facebook', 'tiktok'], true)) {
            return response()->json(['error' => 'Unknown platform'], 400);
        }
        $cfg = $platform === 'tiktok' ? config('studio.tiktok_app') : config('studio.meta_app');
        $configured = ! empty(array_filter($cfg));

        switch ($r->input('action')) {
            case 'start':
            case 'callback':
                return $configured
                    ? response()->json(['error' => 'Not implemented yet', 'code' => 'todo'], 501) // TODO: official OAuth docs, signed state, sealed token
                    : response()->json(['configured' => false, 'code' => 'not_configured', 'message' => "$platform connection is waiting for platform approval of the Studio app"]);
            case 'disconnect':
                $acct = $r->input('accountId');
                if (! is_string($acct) || $acct === '') {
                    return response()->json(['error' => 'accountId is required'], 400);
                }
                $n = DB::table('studio_social_accounts')->where(['id' => $acct, 'agency_id' => $agency, 'platform' => $platform])->update(['status' => 'revoked', 'token_encrypted' => null]);

                return $n ? response()->json(['ok' => true]) : response()->json(['error' => 'Account not found'], 404);
            default:
                return response()->json(['error' => 'Unknown action'], 400);
        }
    }

    // ---- studio-whatsapp ----

    /** Staff member: send this week's drafts to an opted-in number. */
    public function whatsappBuild(Request $r, WhatsAppSender $sender): JsonResponse
    {
        $agency = Access::requireMember($r->user(), $r->input('agencyId'));
        $week = (string) $r->input('weekStart');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $week)) {
            return response()->json(['error' => 'weekStart (YYYY-MM-DD) is required'], 400);
        }
        if (! ($phone = WhatsApp::normalizePhone((string) $r->input('phone')))) {
            return response()->json(['error' => 'Invalid phone number'], 400);
        }
        if (! self::optedIn($agency, $phone)) {
            return response()->json(['error' => 'This number has not opted in', 'code' => 'no_opt_in'], 409);
        }
        $posts = DB::table('studio_posts')->where(['agency_id' => $agency, 'week_start' => $week, 'status' => 'draft'])->orderBy('id')->limit(20)->get(['id', 'headline']);
        if ($posts->isEmpty()) {
            return response()->json(['error' => 'No draft posts for that week'], 404);
        }
        $batch = StudioRow::t('studio_whatsapp_batches')->create(['agency_id' => $agency, 'week_start' => $week, 'phone_e164' => $phone, 'status' => 'pending',
            'items' => $posts->map(fn ($p, $i) => ['n' => $i + 1, 'post_id' => $p->id])->all(), 'created_at' => now()]);
        try {
            $sender->sendText($phone, WhatsApp::format($posts->pluck('headline')->all(), $r->input('language') === 'en' ? 'en' : 'ar'));
        } catch (Throwable) {
            return response()->json(['error' => 'WhatsApp sending is not available yet', 'batchId' => $batch->id], 503); // batch stays pending
        }
        DB::table('studio_whatsapp_batches')->where('id', $batch->id)->update(['status' => 'sent', 'sent_at' => now()]);

        return response()->json(['ok' => true, 'batchId' => $batch->id, 'count' => $posts->count()]);
    }

    private static function optedIn(string $agency, string $phone): bool
    {
        $o = DB::table('studio_whatsapp_opt_ins')->where(['agency_id' => $agency, 'phone_e164' => $phone])->first();

        return $o && ! $o->opted_out_at;
    }

    /** Inbound reply from a trusted relay. Fails closed: HMAC-SHA256 over "{timestamp}.{rawBody}", 5 minutes max age. */
    public function whatsappReply(Request $r, WhatsAppSender $sender): JsonResponse
    {
        $raw = $r->getContent();
        $secret = config('studio.whatsapp_secret');
        $ts = $r->header('x-studio-timestamp');
        $sig = (string) $r->header('x-studio-signature');
        if (! $secret || ! str_starts_with($sig, 'sha256=') || ! preg_match('/^\d{1,12}$/', (string) $ts) || abs(time() - (int) $ts) > 300
            || ! hash_equals(hash_hmac('sha256', "$ts.$raw", $secret), strtolower(substr($sig, 7)))) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        $body = json_decode($raw, true);
        if (! is_array($body)) {
            return response()->json(['error' => 'Bad body'], 400);
        }
        $phone = WhatsApp::normalizePhone((string) ($body['from'] ?? ''));
        $text = is_string($body['text'] ?? null) ? mb_substr($body['text'], 0, 500) : '';
        if (! $phone || $text === '') {
            return response()->json(['ok' => true, 'ignored' => true]);
        }
        if (preg_match(WhatsApp::STOP, $text)) { // opt out everywhere for this number, never message again
            DB::table('studio_whatsapp_opt_ins')->where('phone_e164', $phone)->update(['opted_out_at' => now()]);

            return response()->json(['ok' => true, 'optedOut' => true]);
        }
        // The reply carries no agency, so it must resolve to exactly one agency's open batch for this phone.
        $all = DB::table('studio_whatsapp_batches')->where(['phone_e164' => $phone, 'status' => 'sent'])->orderByDesc('sent_at')->limit(50)->get();
        $stale = $all->filter(fn ($b) => now()->diffInSeconds($b->sent_at, true) > 7 * 86400);
        if ($stale->isNotEmpty()) {
            DB::table('studio_whatsapp_batches')->whereIn('id', $stale->pluck('id'))->update(['status' => 'expired']);
        }
        $open = $all->reject(fn ($b) => $stale->contains('id', $b->id))->values();
        if ($open->isEmpty()) {
            return response()->json(['ok' => true, 'ignored' => true, 'expired' => $stale->isNotEmpty()]);
        }
        if ($open->pluck('agency_id')->unique()->count() > 1) { // refuse rather than guess
            return response()->json(['ok' => true, 'ignored' => true, 'ambiguous' => true]);
        }
        $batch = $open[0];
        if (! self::optedIn($batch->agency_id, $phone)) {
            return response()->json(['ok' => true, 'ignored' => true]);
        }
        $items = json_decode($batch->items, true);
        $p = WhatsApp::parseReply($text, count($items));
        if ($p['unknown'] || (! $p['approvals'] && ! $p['skips'] && ! $p['changes'])) { // never act on a half-understood reply
            try {
                $sender->sendText($phone, WhatsApp::NOT_UNDERSTOOD);
            } catch (Throwable) {
            }

            return response()->json(['ok' => true, 'understood' => false]);
        }
        foreach ([['approvals', 'approved'], ['skips', 'skipped']] as [$key, $status]) {
            $ids = collect($items)->whereIn('n', $p[$key])->pluck('post_id');
            // Only draft -> approved/skipped on this path, and only inside the batch's own agency.
            foreach (DB::table('studio_posts')->whereIn('id', $ids)->where(['agency_id' => $batch->agency_id, 'status' => 'draft'])->pluck('id') as $postId) {
                Posts::setStatus($postId, $status, 'WhatsApp reply', null, true);
            }
        }
        DB::table('studio_whatsapp_batches')->where('id', $batch->id)->update(['status' => 'replied', 'replied_at' => now()]);

        return response()->json(['ok' => true, 'approved' => count($p['approvals']), 'skipped' => count($p['skips']), 'changes' => count($p['changes'])]);
    }

    // ---- brand files (the studio-brand bucket): <agency>/<file>, images + pdf, 20 MB ----

    private const MIMES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf'];

    private const SERVE_ONLY = ['mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime'];

    public function upload(Request $r, string $agency): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $r->validate(['file' => 'required|file|max:20480']);
        $f = $r->file('file');
        $ext = strtolower($f->getClientOriginalExtension());
        if (! isset(self::MIMES[$ext])) {
            throw new StudioException('bad_request', 'That file type is not allowed');
        }
        $path = "$agency/".Str::uuid().".$ext";
        Storage::disk(config('studio.disk'))->put($path, $f->get());

        return response()->json(['path' => $path], 201);
    }

    public function download(Request $r, string $agency): StreamedResponse
    {
        Access::requireMember($r->user(), $agency);

        return $this->stream($agency, (string) $r->query('path'));
    }

    public function signedDownload(Request $r): StreamedResponse
    {
        $path = (string) $r->query('path');
        $res = $this->stream(strtok($path, '/'), $path);
        if ($name = $r->query('download')) {
            $res->headers->set('Content-Disposition', 'attachment; filename="'.addcslashes(basename((string) $name), '"\\').'"');
        }

        return $res;
    }

    /** Short-lived signed URL for <img>/<video> tags (they cannot send a Bearer header). Agency = first path segment. */
    public function signedUrl(Request $r): JsonResponse
    {
        $path = (string) $r->input('path');
        $agency = (string) strtok($path, '/');
        Access::requireMember($r->user(), $agency);
        abort_unless($this->ownPath($agency, $path) && Storage::disk(config('studio.disk'))->exists($path), 404);
        $q = ['path' => $path] + (is_string($r->input('download')) && $r->input('download') !== '' ? ['download' => $r->input('download')] : []);

        return response()->json(['url' => URL::temporarySignedRoute('studio.file', now()->addHour(), $q)]);
    }

    public function deleteFile(Request $r, string $agency): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $path = (string) $r->query('path');
        abort_unless($this->ownPath($agency, $path), 404);
        Storage::disk(config('studio.disk'))->delete($path);

        return response()->json(['ok' => true]);
    }

    private function ownPath(string $agency, string $path): bool
    {
        return str_starts_with($path, "$agency/") && ! str_contains($path, '..') && strlen($path) > strlen($agency) + 1;
    }

    private function stream(string $agency, string $path): StreamedResponse
    {
        $disk = Storage::disk(config('studio.disk'));
        abort_unless($this->ownPath($agency, $path) && $disk->exists($path), 404);

        return $disk->response($path, null, ['Content-Type' => (self::MIMES + self::SERVE_ONLY)[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
    }
}

