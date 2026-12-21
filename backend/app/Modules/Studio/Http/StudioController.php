<?php

namespace App\Modules\Studio\Http;

use App\Modules\Studio\Access;
use App\Modules\Studio\Ai\BrandAi;
use App\Modules\Studio\Ai\Llm;
use App\Modules\Studio\Ai\Ugc;
use App\Modules\Studio\Ai\Video;
use App\Modules\Studio\Ai\Week;
use App\Modules\Studio\Credits;
use App\Modules\Studio\Jobs\RunStudioJob;
use App\Modules\Studio\Models\StudioRow;
use App\Modules\Studio\Posts;
use App\Modules\Studio\StudioException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

// Member-facing API. Generation endpoints take the same JSON as the edge functions (agencyId in the body) but answer
// 202 {jobId, status:'queued'}: the long work runs in a queued job; poll GET /{agency}/jobs?id=... for the output.
class StudioController
{
    // resource => [table, order column, filterable columns]
    private const READ = [
        'brands' => ['studio_brands', 'created_at', ['id', 'status']],
        'strategies' => ['studio_strategies', 'created_at', ['id', 'brand_id']],
        'jobs' => ['studio_jobs', 'created_at', ['id', 'kind', 'status']],
        'assets' => ['studio_assets', 'created_at', ['id', 'job_id', 'kind', 'approved']],
        'credit-entries' => ['studio_credit_entries', 'created_at', ['reason', 'job_id']],
        'posts' => ['studio_posts', 'created_at', ['id', 'brand_id', 'week_start', 'status']],
        'post-events' => ['studio_post_events', 'created_at', ['post_id']],
        'social-accounts' => ['studio_social_accounts', 'connected_at', ['platform', 'status']],
        'settings' => ['studio_settings', 'agency_id', []],
        'reviews' => ['studio_reviews', 'created_at', ['post_id', 'status']],
        'consents' => ['studio_consents', 'created_at', ['id']],
        'characters' => ['studio_characters', 'created_at', ['id']],
        'promotions' => ['studio_promotions', 'created_at', ['id', 'post_id', 'status']],
        'metrics' => ['studio_post_metrics', 'captured_at', ['post_id']],
        'insights' => ['studio_insights', 'computed_at', ['brand_id']],
        'whatsapp-batches' => ['studio_whatsapp_batches', 'created_at', ['week_start', 'status']],
        'whatsapp-opt-ins' => ['studio_whatsapp_opt_ins', 'opted_in_at', []],
        'plan-grants' => ['studio_plan_grants', 'period', []],
    ];

    /** Never returned: the sealed token. */
    private const SAFE = ['studio_social_accounts' => ['id', 'agency_id', 'platform', 'external_id', 'display_name', 'avatar_url', 'status', 'connected_at', 'last_checked_at']];

    public function index(Request $r, string $agency, string $resource): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        [$table, $order, $filters] = self::READ[$resource] ?? abort(404);
        $q = StudioRow::t($table)->where('agency_id', $agency);
        foreach ($filters as $f) {
            if ($r->query($f) !== null) {
                $q->where($f, $r->query($f));
            }
        }
        if ($table === 'studio_posts') { // week range (the Week/Calendar views)
            $r->query('from') && $q->where('week_start', '>=', $r->query('from'));
            $r->query('to') && $q->where('week_start', '<=', $r->query('to'));
        }
        if ($table === 'studio_posts' && is_string($r->query('asset'))) { // the post that uses this picture
            $q->whereRaw('jsonb_exists(asset_ids, ?)', [$r->query('asset')]);
        }
        if ($table === 'studio_assets') { // Library paging: created_at in [from, to), keyset cursor `before` (inclusive; the app dedupes)
            $r->query('from') && $q->where('created_at', '>=', $r->query('from'));
            $r->query('to') && $q->where('created_at', '<', $r->query('to'));
            $r->query('before') && $q->where('created_at', '<=', $r->query('before'));
        }
        $limit = min(max((int) $r->query('limit', 200), 1), 500);

        $q->orderByDesc($order);
        $table === 'studio_assets' && $q->orderByDesc('id');

        return response()->json($q->limit($limit)->get(self::SAFE[$table] ?? ['*'])->toArray());
    }

    public function balance(Request $r, string $agency): JsonResponse
    {
        Access::requireMember($r->user(), $agency);

        return response()->json(['balance' => Credits::balance($agency), 'costs' => DB::table('studio_credit_costs')->get()]);
    }

    /** Agency-wide numbers for the Studio dashboard/campaigns (were RLS selects over every client of the agency). */
    public function leads(Request $r, string $agency): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        if (! \Illuminate\Support\Facades\Schema::hasTable('leads')) {
            return response()->json([]);
        }
        $q = DB::table('leads')->whereIn('client_id', DB::table('clients')->where('agency_id', $agency)->select('id'));
        if ($r->query('since')) {
            $q->where('created_at', '>=', $r->query('since'));
        }

        return response()->json($q->orderByDesc('created_at')->limit(10000)->get(['created_at', 'stage', 'ad_platform', 'order_value', 'campaign_id']));
    }

    public function campaignMetrics(Request $r, string $agency): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $clients = DB::table('clients')->where('agency_id', $agency)->select('id');
        $read = fn (string $t, array $cols) => \Illuminate\Support\Facades\Schema::hasTable($t)
            ? DB::table($t)->whereIn('client_id', $clients)->orderByDesc('spend')->limit(500)->get($cols) : [];

        return response()->json([
            'tiktok' => $read('tiktok_campaigns', ['campaign_id', 'campaign_name', 'spend', 'clicks', 'impressions', 'real_conversations']),
            'meta' => $read('meta_campaigns', ['campaign_id', 'campaign_name', 'spend', 'clicks', 'impressions']),
        ]);
    }

    // ---- generation (needs the 'clients' permission, like authorizeAgencyAdmin) ----

    public function generate(Request $r): JsonResponse
    {
        $a = Access::requireManage($r->user(), $r->input('agencyId'));
        $v = $r->validate([
            'kind' => ['required', Rule::in(['image', 'carousel'])], 'quality' => ['required', Rule::in(['fast', 'best'])],
            'prompt' => ['required', 'string', 'min:3', 'max:2000'], 'brandId' => ['nullable', 'string'], 'aspectRatio' => ['nullable', Rule::in(['1:1', '4:5', '9:16', '16:9'])],
        ]);
        $this->ownBrand($a, $v['brandId'] ?? null, false);
        $aspect = $v['kind'] === 'carousel' ? '4:5' : ($v['aspectRatio'] ?? '1:1'); // a carousel is always 4:5 so its slides match

        return $this->queue($r, $a, $v['kind'], $v['quality'], ['task' => $v['kind'], 'prompt' => $v['prompt'], 'brandId' => $v['brandId'] ?? null, 'aspectRatio' => $aspect]);
    }

    public function strategy(Request $r): JsonResponse
    {
        $a = Access::requireManage($r->user(), $r->input('agencyId'));
        $v = $r->validate(['brandId' => 'required|string', 'businessInfo' => 'required|string|min:10|max:5000', 'competitors' => 'nullable|array']);
        $this->needLlm();
        $this->ownBrand($a, $v['brandId']);
        $comp = array_slice(array_map(fn ($c) => mb_substr($c, 0, 200), array_filter($v['competitors'] ?? [], fn ($c) => is_string($c) && trim($c))), 0, 10);

        return $this->queue($r, $a, 'strategy', 'best', ['task' => 'strategy', 'brandId' => $v['brandId'], 'businessInfo' => trim($v['businessInfo']), 'competitors' => array_values($comp)]);
    }

    public function brandAi(Request $r): JsonResponse
    {
        $a = Access::requireManage($r->user(), $r->input('agencyId'));
        $action = $r->input('action');
        if (! in_array($action, ['directions', 'read-guideline'], true)) {
            return response()->json(['error' => 'Unknown action'], 400);
        }
        $this->needLlm();
        if ($action === 'directions') {
            $t = fn ($k, $max) => is_string($r->input($k)) ? mb_substr(trim($r->input($k)), 0, $max) : '';
            [$cat, $desc, $vibe] = [$t('category', 100), $t('description', 1000), $t('vibe', 500)];
            if (! $cat || ! $desc || ! $vibe) {
                return response()->json(['error' => 'Category, description and vibe are required'], 400);
            }
            $input = ['task' => 'directions', 'category' => $cat, 'description' => $desc, 'vibe' => $vibe, 'language' => $r->input('language') === 'en' ? 'en' : 'ar'];
        } else {
            if (! is_string($r->input('brandId')) || ! BrandAi::guidelineMediaType($a, $r->input('path'))) {
                return response()->json(['error' => 'That file is not allowed'], 400);
            }
            $this->ownBrand($a, $r->input('brandId'));
            $input = ['task' => 'read-guideline', 'brandId' => $r->input('brandId'), 'path' => $r->input('path')];
        }

        return $this->queue($r, $a, 'strategy', 'fast', $input);
    }

    public function week(Request $r): JsonResponse
    {
        $a = Access::requireManage($r->user(), $r->input('agencyId'));
        $brand = $r->input('brandId');
        if (! is_string($brand) || $brand === '') {
            return response()->json(['error' => 'brandId is required'], 400);
        }
        if (! Week::isIsoDate($r->input('weekStart'))) {
            return response()->json(['error' => 'weekStart must be a date like 2026-11-09'], 400);
        }
        $this->needLlm();
        $this->ownBrand($a, $brand); // checked before any charge
        $week = $r->input('weekStart');
        $existing = DB::table('studio_posts')->where(['brand_id' => $brand, 'agency_id' => $a, 'week_start' => $week])->exists();
        if ($existing && $r->input('regenerate') !== true) {
            $posts = StudioRow::t('studio_posts')->where(['brand_id' => $brand, 'agency_id' => $a, 'week_start' => $week])->orderBy('created_at')->get();

            return response()->json(['posts' => $posts, 'existing' => true]);
        }

        return $this->queue($r, $a, 'strategy', 'fast', ['task' => 'week', 'brandId' => $brand, 'weekStart' => $week, 'regenerate' => $r->input('regenerate') === true,
            'language' => $r->input('language') === 'en' ? 'en' : 'ar', 'count' => min(7, max(1, (int) $r->input('count') ?: 5))]);
    }

    public function video(Request $r): JsonResponse
    {
        $a = Access::requireManage($r->user(), $r->input('agencyId'));
        $v = $r->validate(['brandId' => 'required|string', 'quality' => ['required', Rule::in(['fast', 'best'])], 'brief' => 'required|string|min:5|max:2000',
            'durationSec' => 'required|numeric|min:'.Video::MIN_SEC.'|max:'.Video::MAX_SEC, 'language' => 'nullable|string']);
        $this->needLlm();
        $this->ownBrand($a, $v['brandId']);

        return $this->queue($r, $a, 'video', $v['quality'], ['task' => 'video', 'brandId' => $v['brandId'], 'brief' => trim($v['brief']), 'durationSec' => $v['durationSec'],
            'language' => ($v['language'] ?? '') === 'en' ? 'en' : 'ar']);
    }

    public function ugc(Request $r): JsonResponse
    {
        $a = Access::requireManage($r->user(), $r->input('agencyId'));
        $v = $r->validate(['brandId' => 'required|string', 'productInfo' => 'required|string|min:10|max:3000', 'dialect' => ['required', Rule::in(Ugc::DIALECTS)],
            'quality' => ['required', Rule::in(['fast', 'best'])], 'durationSec' => 'required|numeric', 'characterId' => 'nullable|string']);
        $this->needLlm();
        $this->ownBrand($a, $v['brandId']);
        if (! empty($v['characterId'])) { // a character needs its own live consent, checked at use time
            $ch = DB::table('studio_characters')->where(['id' => $v['characterId'], 'agency_id' => $a])->first();
            Ugc::assertConsent($ch, $ch ? DB::table('studio_consents')->where('id', $ch->consent_id)->first() : null);
        }

        return $this->queue($r, $a, 'ugc', $v['quality'], ['task' => 'ugc', 'brandId' => $v['brandId'], 'productInfo' => trim($v['productInfo']), 'dialect' => $v['dialect'],
            'durationSec' => Ugc::clamp($v['durationSec']), 'characterId' => $v['characterId'] ?? null]);
    }

    private function queue(Request $r, string $agency, string $kind, string $quality, array $input): JsonResponse
    {
        $id = Credits::reserve($agency, $kind, $quality, $input, $r->user()->id);
        RunStudioJob::dispatch($id);

        return response()->json(['jobId' => $id, 'status' => 'queued'], 202);
    }

    private function needLlm(): void
    {
        if (! Llm::available()) {
            throw new StudioException('conflict', 'This is not available right now');
        }
    }

    private function ownBrand(string $agency, ?string $brand, bool $required = true): void
    {
        if (($required || $brand) && ! DB::table('studio_brands')->where(['id' => $brand, 'agency_id' => $agency])->exists()) {
            throw new StudioException('not_found', 'Brand not found');
        }
    }

    // ---- brands, assets ----

    private function brandRules(): array
    {
        return ['name' => 'string|min:1|max:200', 'logo_path' => 'nullable|string|max:500', 'colors' => 'array', 'fonts' => 'array', 'tone' => 'nullable|string|max:2000',
            'guideline_path' => 'nullable|string|max:500', 'notes' => 'nullable|string|max:5000', 'status' => Rule::in(['draft', 'ready'])];
    }

    public function createBrand(Request $r, string $agency): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $v = $r->validate(['name' => 'required|'.$this->brandRules()['name']] + $this->brandRules());

        return response()->json(StudioRow::t('studio_brands')->create($v + ['agency_id' => $agency, 'created_at' => now(), 'updated_at' => now()])->refresh(), 201);
    }

    public function updateBrand(Request $r, string $agency, string $id): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $brand = StudioRow::t('studio_brands')->where(['id' => $id, 'agency_id' => $agency])->firstOrFail();
        $brand->update($r->validate($this->brandRules()));

        return response()->json($brand->refresh());
    }

    /** Members may only flip `approved` on an asset of their agency. */
    public function approveAsset(Request $r, string $agency, string $id): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $v = $r->validate(['approved' => 'required|boolean']);
        $asset = StudioRow::t('studio_assets')->where(['id' => $id, 'agency_id' => $agency])->firstOrFail();
        $asset->update(['approved' => $v['approved']]);

        return response()->json($asset->refresh());
    }

    public function saveAsset(Request $r, string $agency): JsonResponse
    {
        Access::requireManage($r->user(), $agency);

        return response()->json(Posts::saveAsset($agency, $r->input('path'), $r->input('kind'), $r->input('meta')), 201);
    }

    // ---- posts ----

    public function createPost(Request $r, string $agency): JsonResponse
    {
        Access::requireManage($r->user(), $agency);
        $v = $r->validate(['brandId' => 'required|string', 'assetId' => 'required|string', 'format' => 'required|string', 'weekStart' => 'required|date_format:Y-m-d',
            'caption' => 'nullable|string', 'headline' => 'nullable|string', 'cta' => 'nullable|string']);

        return response()->json(Posts::addFromAsset($agency, $v['brandId'], $v['assetId'], $v['format'], $v['caption'] ?? '', $v['headline'] ?? '', $v['cta'] ?? '', $v['weekStart']), 201);
    }

    public function updatePost(Request $r, string $agency, string $id): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $this->ownPost($agency, $id);
        $v = $r->validate(['caption' => 'string|max:5000', 'hashtags' => 'array', 'headline' => 'string|max:300', 'cta' => 'string|max:300', 'scheduled_for' => 'nullable|date']);

        return response()->json(Posts::edit($id, $v));
    }

    public function postStatus(Request $r, string $agency, string $id): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $this->ownPost($agency, $id);
        $status = Posts::setStatus($id, (string) $r->input('status'), $r->input('note'), $r->user()->id, $r->user()->isPlatformAdmin());

        return response()->json(['status' => $status]);
    }

    public function postAssets(Request $r, string $agency, string $id): JsonResponse
    {
        Access::requireManage($r->user(), $agency);
        $this->ownPost($agency, $id);
        Posts::setAssets($id, (array) $r->input('assetIds', []));

        return response()->json(['ok' => true]);
    }

    private function ownPost(string $agency, string $id): void
    {
        if (! DB::table('studio_posts')->where(['id' => $id, 'agency_id' => $agency])->exists()) {
            throw new StudioException('not_found');
        }
    }

    public function addMetrics(Request $r, string $agency): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $cols = ['views', 'reach', 'likes', 'comments', 'saves', 'shares', 'chats', 'orders'];
        $v = $r->validate(['postId' => 'required|string', 'source' => ['nullable', Rule::in(['manual', 'import', 'api'])]] + array_fill_keys($cols, 'nullable|integer|min:0'));
        $this->ownPost($agency, $v['postId']); // numbers cannot be attached to someone else's post

        return response()->json(StudioRow::t('studio_post_metrics')->create(['agency_id' => $agency, 'post_id' => $v['postId'], 'source' => $v['source'] ?? 'manual', 'captured_at' => now()]
            + array_intersect_key($v, array_flip($cols)))->refresh(), 201);
    }

    // ---- accounts, consents, characters ----

    public function disconnect(Request $r, string $agency, string $id): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $n = DB::table('studio_social_accounts')->where(['id' => $id, 'agency_id' => $agency])->update(['status' => 'revoked', 'token_encrypted' => null]);

        return $n ? response()->json(['ok' => true]) : response()->json(['error' => 'Account not found'], 404);
    }

    public function createConsent(Request $r, string $agency): JsonResponse
    {
        Access::requireMember($r->user(), $agency);$u = $r->user();
        $v = $r->validate(['subject_name' => 'required|string|max:200', 'relation' => ['required', Rule::in(['owner', 'employee', 'model', 'customer'])],
            'reference_asset_ids' => 'array|max:10', 'consent_text_version' => 'required|string|max:100']);

        return response()->json(StudioRow::t('studio_consents')->create($v + ['agency_id' => $agency, 'signed_by' => $u->id, 'signed_at' => now(), 'created_at' => now()])->refresh(), 201);
    }

    /** False (200 {revoked:false}) when it was already revoked. */
    public function revokeConsent(Request $r, string $agency, string $id): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        DB::table('studio_consents')->where(['id' => $id, 'agency_id' => $agency])->exists() || throw new StudioException('not_found');

        return response()->json(['revoked' => DB::table('studio_consents')->where('id', $id)->whereNull('revoked_at')->update(['revoked_at' => now()]) === 1]);
    }

    public function createCharacter(Request $r, string $agency): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $v = $r->validate(['name' => 'required|string|max:200', 'consent_id' => 'required|string', 'reference_asset_ids' => 'array|max:10']);
        try {
            return response()->json(DB::transaction(fn () => StudioRow::t('studio_characters')->create($v + ['agency_id' => $agency, 'created_at' => now()])->refresh()), 201);
        } catch (\Illuminate\Database\QueryException $e) {
            throw str_contains($e->getMessage(), 'STUDIO_CONSENT_REQUIRED') ? new StudioException('consent_required') : $e;
        }
    }

    // ---- promotions: a request to the ads team; launching lives in IntegrationController ----

    public function requestPromotion(Request $r, string $agency): JsonResponse
    {
        Access::requireMember($r->user(), $agency);
        $v = $r->validate(['postId' => 'required|string', 'platform' => ['required', Rule::in(['tiktok', 'meta'])], 'daily_budget_usd' => 'required|numeric|gt:0|max:1000',
            'days' => 'required|integer|min:1|max:90', 'objective' => ['required', Rule::in(['messages', 'traffic', 'awareness'])], 'audience' => 'array', 'note' => 'nullable|string|max:1000']);
        $this->ownPost($agency, $v['postId']);

        return response()->json(StudioRow::t('studio_promotions')->create(['agency_id' => $agency, 'post_id' => $v['postId'], 'platform' => $v['platform'], 'daily_budget_usd' => $v['daily_budget_usd'],
            'days' => $v['days'], 'objective' => $v['objective'], 'audience' => $v['audience'] ?? new \stdClass, 'note' => $v['note'] ?? null, 'status' => 'requested',
            'requested_by' => $r->user()->id, 'created_at' => now()])->refresh(), 201);
    }

    /** requested -> approved: needs the 'campaigns' permission (or platform admin). */
    public function approvePromotion(Request $r, string $agency, string $id): JsonResponse
    {
        $u = $r->user();
        Access::requireMember($u, $agency);
        if (! $u->hasAgencyPermission($agency, 'campaigns') && ! $u->isPlatformAdmin()) {
            throw new StudioException('forbidden');
        }

        return $this->movePromotion($agency, $id, ['requested'], ['status' => 'approved', 'error' => null]);
    }

    /** Any staff may cancel before launch (requested, approved, failed; never while launching or after launched). */
    public function cancelPromotion(Request $r, string $agency, string $id): JsonResponse
    {
        Access::requireMember($r->user(), $agency);

        return $this->movePromotion($agency, $id, ['requested', 'approved', 'failed'], ['status' => 'cancelled']);
    }

    private function movePromotion(string $agency, string $id, array $from, array $to): JsonResponse
    {
        return DB::transaction(function () use ($agency, $id, $from, $to) {
            $p = DB::table('studio_promotions')->where(['id' => $id, 'agency_id' => $agency])->lockForUpdate()->first() ?? throw new StudioException('not_found');
            if (! in_array($p->status, $from, true)) {
                throw new StudioException('bad_transition');
            }
            DB::table('studio_promotions')->where('id', $id)->update($to);

            return response()->json(['status' => $to['status']]);
        });
    }
}



