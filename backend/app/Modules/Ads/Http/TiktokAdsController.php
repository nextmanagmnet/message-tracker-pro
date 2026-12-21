<?php

namespace App\Modules\Ads\Http;

use App\Models\Client;
use App\Modules\Ads\Models\AdLaunch;
use App\Modules\Ads\Models\AdMedia;
use App\Modules\Ads\Models\TiktokAccount;
use App\Modules\Ads\Support\AdReview;
use App\Modules\Ads\Support\Bc;
use App\Modules\Ads\Support\CampaignAccess;
use App\Modules\Ads\Support\Llm;
use App\Modules\Ads\Support\Pixel;
use App\Modules\Ads\Support\TikTok;
use App\Modules\Ads\Support\TikTokApiError;
use App\Modules\Ads\Support\TiktokAds;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

// tiktok-ads: AI campaign launcher. Agency staff with the "campaigns" permission only (own clients, or a linked user who
// allows it); the TikTok token never leaves the server. Nothing spends unless the request carries confirm: true.
class TiktokAdsController extends AdsController
{
    protected const ACTIONS = ['options', 'workspace', 'upload-file', 'regions', 'upload-media', 'ai-suggest', 'ai-review', 'launch', 'status', 'set-status', 'add-ads'];

    private const RECONNECT = 'Reconnect TikTok on the Connections page to allow this (new permissions were approved).';

    private const VIDEO_EXT = ['mp4', 'mov', 'mpeg', 'avi', 'webm'];

    private const IMAGE_EXT = ['jpg', 'jpeg', 'png'];

    private Client $client;

    private bool $managed;

    private TiktokAccount $account;

    public function __invoke(Request $request, string $action): JsonResponse
    {
        abort_unless(in_array($action, static::ACTIONS, true), 400, 'Unknown action');
        $this->client = $this->client($request);
        $this->managed = CampaignAccess::campaigns($request->user(), $this->client);
        $account = TiktokAccount::where('client_id', $this->client->id)->first();
        if (! $account?->access_token) {
            return response()->json(['error' => 'Connect a TikTok ad account first', 'code' => 'not_connected'], 400);
        }
        $this->account = $account;
        try {
            return parent::__invoke($request, $action);
        } catch (TikTokApiError $e) {
            report($e);

            return response()->json(['error' => $this->errorText($e)], 502);
        }
    }

    private function errorText(Throwable $e): string
    {
        return $e instanceof TikTokApiError && $e->isScopeError() ? self::RECONNECT : $e->getMessage();
    }

    /** A TikTok read that may be blocked by a missing scope; the wizard shows a "reconnect" state instead. */
    private function attempt(callable $fn): array
    {
        try {
            return ['data' => $fn(), 'reconnect' => false, 'error' => null];
        } catch (Throwable $e) {
            $reconnect = $e instanceof TikTokApiError && $e->isScopeError();

            return ['data' => null, 'reconnect' => $reconnect, 'error' => $this->errorText($e)];
        }
    }

    private function get(string $path, array $params = []): array
    {
        return TikTok::call($path, $this->account->access_token, ['advertiser_id' => $this->account->advertiser_id] + $params);
    }

    private function post(string $path, array $body): array
    {
        return TikTok::call($path, $this->account->access_token, [], ['advertiser_id' => $this->account->advertiser_id] + $body);
    }

    private function recentAds(): array
    {
        return $this->get('ad/get/', ['page_size' => 50, 'fields' => ['ad_id', 'ad_name', 'video_id', 'image_ids', 'identity_id', 'identity_type', 'identity_authorized_bc_id']])['list'] ?? [];
    }

    private function uploadImage(string $url): string
    {
        return (string) ($this->post('file/image/ad/upload/', ['upload_type' => 'UPLOAD_BY_URL', 'image_url' => $url, 'file_name' => (string) Str::uuid()])['image_id'] ?? '');
    }

    /** A video's cover as an ad image: reuse one an earlier ad used, else upload TikTok's poster frame. */
    private function coverFor(string $videoId, ?array $ads = null): array
    {
        foreach ($ads ?? [] as $a) {
            if (($a['video_id'] ?? null) === $videoId && is_array($a['image_ids'] ?? null)) {
                return $a['image_ids'];
            }
        }
        $poster = $this->get('file/video/ad/info/', ['video_ids' => [$videoId]])['list'][0]['video_cover_url'] ?? null;
        if (! is_string($poster)) {
            throw new RuntimeException('TikTok has no cover for this video yet; try again shortly');
        }

        return [$this->uploadImage($poster)];
    }

    /** mediaIds: an ad_media row id, "video:<ad-library id>" or "spark:<TikTok post id>". */
    private function resolveCreatives(array $mediaIds): array
    {
        $ads = null;
        $out = [];
        foreach ($mediaIds as $m) {
            if (str_starts_with($m, 'spark:')) {
                $out[] = ['tiktokItemId' => substr($m, 6)];

                continue;
            }
            $videoId = str_starts_with($m, 'video:') ? substr($m, 6) : '';
            $imageIds = [];
            if ($videoId === '') {
                $media = Str::isUuid($m) ? AdMedia::where('id', $m)->where('client_id', $this->client->id)->first() : null;
                if (! $media || $media->status !== 'ready') {
                    throw new RuntimeException('A chosen video is not ready on TikTok yet');
                }
                if ($media->kind !== 'video' || ! $media->tiktok_video_id) {
                    throw new RuntimeException('TikTok ads need a video; pictures are used as the cover only');
                }
                $videoId = $media->tiktok_video_id;
                $imageIds = $media->tiktok_image_id ? [$media->tiktok_image_id] : [];
            }
            // Earlier ads only save an upload; without the Ads Management scope fall back to the poster frame.
            if (! $imageIds) {
                $ads ??= rescue(fn () => $this->recentAds(), [], false);
                $imageIds = $this->coverFor($videoId, $ads);
            }
            $out[] = ['videoId' => $videoId, 'imageIds' => $imageIds];
        }

        return $out;
    }

    private function pixelIdFor(string $code): string
    {
        $id = $this->get('pixel/list/', ['code' => $code])['pixels'][0]['pixel_id'] ?? null;
        if (! $id) {
            throw new RuntimeException('TikTok did not return the pixel; try again in a minute');
        }

        return (string) $id;
    }

    private function loadLaunch(mixed $id): ?AdLaunch
    {
        return is_string($id) && Str::isUuid($id) ? AdLaunch::where('id', $id)->where('client_id', $this->client->id)->first() : null;
    }

    /** What the account's own TikTok ads achieved in the last week: the facts a media buyer starts from. */
    private function accountHistory(): array
    {
        $campaigns = DB::table('tiktok_campaigns')->where('client_id', $this->client->id)->orderByDesc('spend')->limit(5)
            ->get(['campaign_name', 'spend', 'clicks', 'impressions', 'real_conversations']);
        $chats = DB::table('leads')->where('client_id', $this->client->id)->where('ad_platform', 'tiktok')->where('created_at', '>=', now()->subDays(7))->count();
        $spend = $campaigns->sum(fn ($c) => (float) $c->spend);

        return ['campaigns' => $campaigns, 'chats' => $chats, 'costPerChat' => $chats >= 5 && $spend > 0 ? round($spend / $chats, 2) : null];
    }

    private function connectedNumbers(): \Illuminate\Support\Collection
    {
        return Schema::hasTable('whatsapp_numbers')
            ? DB::table('whatsapp_numbers')->where('client_id', $this->client->id)->where('status', 'connected')->get(['id', 'phone_number'])
            : collect();
    }

    protected function options(Request $request): JsonResponse
    {
        $identities = $this->attempt(fn () => $this->get('identity/get/', ['page_size' => 100]));
        $ads = $this->attempt(fn () => $this->recentAds());
        $library = $this->attempt(fn () => $this->get('file/video/ad/search/', ['page_size' => 50]));
        $info = $this->attempt(fn () => $this->get('advertiser/info/', ['advertiser_ids' => [$this->account->advertiser_id], 'fields' => ['balance', 'currency', 'country']]));
        $pixel = $this->attempt(fn () => Pixel::ensure($this->client->id));
        $fromAds = $ads['data'] ?? [];
        // identity/get needs a newer scope; until then reuse the identities earlier ads ran from.
        $ids = [];
        foreach ($identities['data']['identity_list'] ?? [] as $i) {
            $ids[(string) $i['identity_id']] = ['id' => (string) $i['identity_id'], 'type' => (string) $i['identity_type'],
                'bcId' => ! empty($i['identity_authorized_bc_id']) ? (string) $i['identity_authorized_bc_id'] : null, 'name' => is_string($i['display_name'] ?? null) ? $i['display_name'] : null];
        }
        foreach ($fromAds as $a) {
            if (! empty($a['identity_id']) && ! isset($ids[(string) $a['identity_id']])) {
                $ids[(string) $a['identity_id']] = ['id' => (string) $a['identity_id'], 'type' => (string) ($a['identity_type'] ?? ''),
                    'bcId' => ! empty($a['identity_authorized_bc_id']) ? (string) $a['identity_authorized_bc_id'] : null, 'name' => null];
            }
        }
        $videos = [];
        foreach ($library['data']['list'] ?? [] as $v) {
            $videos[(string) $v['video_id']] = ['id' => (string) $v['video_id'], 'name' => is_string($v['file_name'] ?? null) ? $v['file_name'] : null,
                'cover' => is_string($v['video_cover_url'] ?? null) ? $v['video_cover_url'] : null];
        }
        foreach ($fromAds as $a) {
            if (! empty($a['video_id']) && ! isset($videos[(string) $a['video_id']])) {
                $videos[(string) $a['video_id']] = ['id' => (string) $a['video_id'], 'name' => $a['ad_name'] ?? null, 'cover' => null];
            }
        }
        $adv = $info['data']['list'][0] ?? null;
        $balance = $adv ? ['amount' => (float) ($adv['balance'] ?? 0), 'currency' => (string) ($adv['currency'] ?? 'USD')] : null;
        // A managed account is paid from the agency's Business Center, which is where its credit is held.
        if ($this->account->managed_by_agency_id) {
            $bc = DB::table('bc_accounts')->where('agency_id', $this->account->managed_by_agency_id)->where('advertiser_id', $this->account->advertiser_id)->first();
            $credit = $bc ? rescue(fn () => Bc::advertiserBalance($bc->bc_id, $this->account->access_token, $this->account->advertiser_id), null, false) : null;
            if (($credit['balance'] ?? null) !== null) {
                $balance = ['amount' => $credit['balance'], 'currency' => $credit['currency'] ?? ($balance['currency'] ?? 'USD')];
            }
        }

        return response()->json([
            'identities' => array_values($ids), 'videos' => array_values($videos),
            // A linked user's phone numbers stay private: the agency picks by label (last 4 digits).
            'numbers' => $this->connectedNumbers()->map(fn ($n) => ['id' => $n->id, 'phone_number' => $this->managed ? '•••• '.substr((string) $n->phone_number, -4) : $n->phone_number])->values(),
            'pixel' => $pixel['data'], 'pixelError' => $pixel['error'], 'balance' => $balance,
            'country' => is_string($adv['country'] ?? null) ? $adv['country'] : null, 'ctas' => TiktokAds::CTAS, 'maxBudget' => TiktokAds::maxBudget(),
            'reconnect' => ['identities' => $identities['reconnect'], 'library' => $library['reconnect'], 'upload' => $library['reconnect'], 'ads' => $ads['reconnect']],
        ]);
    }

    // Everything the wizard shows from this client's own tables, through here so an agency running ads for a linked user needs no read access to their data.
    protected function workspace(Request $request): JsonResponse
    {
        $c = $this->client->id;

        return response()->json([
            'launches' => AdLaunch::where('client_id', $c)->orderByDesc('created_at')->limit(5)->get(),
            'media' => AdMedia::where('client_id', $c)->where('kind', 'video')->orderByDesc('created_at')->limit(20)->get(),
            'products' => DB::table('products')->where('client_id', $c)->orderByDesc('created_at')->limit(50)->get(['id', 'name', 'videos'])
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'videos' => json_decode($p->videos, true)])->values(),
        ]);
    }

    /** Replaces the Supabase signed upload URL: the browser sends the file here, it lands in this client's media folder. */
    protected function uploadFile(Request $request): JsonResponse
    {
        $request->validate(['file' => 'required|file|max:512000']);
        $ext = strtolower($request->file('file')->getClientOriginalExtension());
        if (! in_array($ext, [...self::VIDEO_EXT, ...self::IMAGE_EXT], true)) {
            return response()->json(['error' => 'Use an MP4/MOV video or a JPG/PNG picture'], 400);
        }
        $path = $request->file('file')->storeAs("ad-media/{$this->client->id}", Str::uuid().'.'.$ext, config('wob.media_disk'));

        $rel = substr($path, strlen('ad-media/'));

        // url: a day-long signed link so the browser can preview it
        return response()->json(['path' => $rel, 'url' => \Illuminate\Support\Facades\URL::temporarySignedRoute('ads.media.file', now()->addDay(), ['p' => $rel])]);
    }

    protected function regions(Request $request): JsonResponse
    {
        // ponytail: the city-level list is ~4 MB for the whole world; cache it if this gets slow.
        $country = is_string($request->input('country')) ? strtoupper($request->input('country')) : '';
        $d = $this->get('tool/region/', ['placements' => json_encode(['PLACEMENT_TIKTOK']), 'objective_type' => 'LEAD_GENERATION',
            'level_range' => $country ? 'TO_CITY' : 'TO_COUNTRY', 'language' => $request->input('language') === 'ar' ? 'ar' : 'en']);
        $regions = collect($d['region_info'] ?? [])->filter(fn ($r) => $country ? $r['region_code'] === $country && $r['level'] !== 'COUNTRY' : $r['level'] === 'COUNTRY')
            ->map(fn ($r) => ['id' => (string) $r['location_id'], 'name' => (string) $r['name'], 'code' => (string) $r['region_code'], 'level' => $r['level']])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return response()->json(['regions' => $regions]);
    }

    protected function uploadMedia(Request $request): JsonResponse
    {
        $cid = $this->client->id;
        $path = is_string($request->input('storagePath')) ? $request->input('storagePath') : '';
        $productUrl = is_string($request->input('productUrl')) ? $request->input('productUrl') : '';
        $catalogPrefix = Storage::disk('public')->url("catalog/{$cid}/");
        if ($path !== '' ? ! str_starts_with($path, "{$cid}/") || str_contains($path, '..') : ! str_starts_with($productUrl, $catalogPrefix)) {
            return response()->json(['error' => "Upload the file to this client's media first"], 400);
        }
        $ext = strtolower(pathinfo(parse_url($path ?: $productUrl, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));
        $kind = in_array($ext, self::VIDEO_EXT, true) ? 'video' : (in_array($ext, self::IMAGE_EXT, true) ? 'image' : null);
        if (! $kind) {
            return response()->json(['error' => 'Use an MP4/MOV video or a JPG/PNG picture'], 400);
        }
        $media = AdMedia::create(['client_id' => $cid, 'kind' => $kind, 'storage_path' => $path ?: $productUrl,
            'file_name' => is_string($request->input('fileName')) ? mb_substr($request->input('fileName'), 0, 200) : null, 'status' => 'processing']);
        try {
            $url = $productUrl;
            if ($path !== '') {
                if (! Storage::disk(config('wob.media_disk'))->exists("ad-media/{$path}")) {
                    throw new RuntimeException('The uploaded file was not found');
                }
                $url = URL::temporarySignedRoute('ads.media.file', now()->addHour(), ['p' => $path]);
            }
            $patch = ['status' => 'ready', 'error' => null];
            if ($kind === 'video') {
                $d = $this->post('file/video/ad/upload/', ['upload_type' => 'UPLOAD_BY_URL', 'video_url' => $url, 'file_name' => $media->id]);
                $v = (array_is_list($d) ? ($d[0] ?? []) : ($d['list'][0] ?? [])) ?: [];
                $patch['tiktok_video_id'] = (string) ($v['video_id'] ?? '');
                if ($patch['tiktok_video_id'] === '') {
                    throw new RuntimeException('TikTok did not return the video id');
                }
                $patch['tiktok_image_id'] = is_string($v['video_cover_url'] ?? null) ? $this->uploadImage($v['video_cover_url']) : ($this->coverFor($patch['tiktok_video_id'])[0] ?? null);
            } else {
                $patch['tiktok_image_id'] = $this->uploadImage($url);
            }
            $media->update($patch);

            return response()->json(['media' => $media->fresh()]);
        } catch (Throwable $e) {
            $message = $this->errorText($e);
            $media->update(['status' => 'failed', 'error' => $message]);

            return response()->json(['error' => $message], 502);
        }
    }

    protected function aiSuggest(Request $request): JsonResponse
    {
        if (! Llm::has()) {
            return response()->json(['error' => 'AI is not configured'], 503);
        }
        $cid = $this->client->id;
        $settings = Schema::hasTable('ai_agent_settings') ? DB::table('ai_agent_settings')->where('client_id', $cid)->first() : null;
        $products = DB::table('products')->where('client_id', $cid)->orderByDesc('created_at')->limit(15)->get(['id', 'name', 'description', 'price', 'currency', 'in_stock']);
        $product = $products->firstWhere('id', $request->input('productId'));
        $language = $request->input('language') === 'ar' ? 'Arabic' : 'English';
        $min = TiktokAds::MIN_DAILY_BUDGET;
        $max = TiktokAds::MAX_DAILY_BUDGET;
        $textMax = TiktokAds::MAX_AD_TEXT;
        $raw = Llm::json(config('ads.reply_model'),
            'You write TikTok in-feed ads for a small business. People tap the ad and land in a WhatsApp chat with the business. '
            ."Return exactly 3 different ad texts in {$language}, each at most {$textMax} characters, no hashtags, no emojis, "
            .'no prices or claims that are not in the business info. Also return the short first WhatsApp message the customer sends '
            ."(in {$language}, written as the customer, e.g. asking about the product), the most likely target country as an "
            .'ISO 3166-1 alpha-2 code, an age range (18 or older) and a gender (GENDER_UNLIMITED unless the product is clearly for one gender). '
            ."Think like an experienced media buyer: also choose a daily budget in USD (between {$min} and {$max}; "
            .'if past results show a cost per chat, size it so the ad can get about 50 chats a week, and keep it affordable for the given balance), '
            .'the best call-to-action, and a one or two sentence rationale for the audience, budget and angle. '
            ."Use the account's past results when given: repeat what worked, do not copy it word for word.",
            json_encode(['business' => $this->client->name, 'about' => $settings->business_knowledge ?? '', 'tone' => ($settings->tone_profile ?? null) ?: ($settings->tone ?? ''),
                'goal' => mb_substr((string) $request->input('goal', ''), 0, 300), 'promote' => $product, 'balance' => is_numeric($request->input('balance')) ? (float) $request->input('balance') : null,
                'pastWeek' => $this->accountHistory(), 'catalog' => $products->map(fn ($p) => ['name' => $p->name, 'price' => $p->price, 'currency' => $p->currency])]),
            TiktokAds::suggestionSchema(), 'low', 1024);
        $suggestion = TiktokAds::parseSuggestion($raw);

        return $suggestion ? response()->json(['suggestion' => $suggestion]) : response()->json(['error' => 'The AI could not suggest an ad; try again or write your own'], 502);
    }

    protected function aiReview(Request $request): JsonResponse
    {
        $num = fn ($v, $d = 0) => is_numeric($v) ? (float) $v : $d;
        $past = $this->accountHistory();
        $plan = [
            'dailyBudget' => $num($request->input('dailyBudget')), 'ageMin' => $num($request->input('ageMin'), 18), 'ageMax' => $num($request->input('ageMax'), 65),
            'mediaCount' => (int) $num($request->input('mediaCount')),
            'texts' => array_values(array_filter((array) $request->input('texts', []), fn ($t) => is_string($t) && trim($t) !== '')),
            'message' => is_string($request->input('message')) ? $request->input('message') : '', 'balance' => is_numeric($request->input('balance')) ? (float) $request->input('balance') : null,
            'costPerChat' => $past['costPerChat'],
        ];
        $issues = AdReview::reviewPlan($plan);
        $cap = TiktokAds::maxBudget();
        $advice = null;
        if (Llm::has()) {
            $language = $request->input('language') === 'ar' ? 'Arabic' : 'English';
            $min = TiktokAds::MIN_DAILY_BUDGET;
            $textMax = TiktokAds::MAX_AD_TEXT;
            $raw = Llm::json(config('ads.reply_model'),
                "You are a senior TikTok media buyer reviewing a small business's campaign before it goes live. People tap the ad and land in a WhatsApp chat. Write in {$language}. "
                .'"summary": 2-3 plain sentences: the verdict, the biggest risk and the single best improvement, using only the numbers given (the checks already found: '.json_encode($issues).'). '
                ."\"texts\": up to 3 improved versions of the ad texts (at most {$textMax} characters each, no hashtags, no emojis, no invented prices or claims; empty list if the current ones are good). "
                .'"message": a better first WhatsApp message written as the customer, or an empty string to keep the current one. '
                ."\"daily_budget\": a daily USD budget between {$min} and {$cap} if the current one should change, else the current one. Never promise results.",
                json_encode(['plan' => $plan, 'goal' => mb_substr((string) $request->input('goal', ''), 0, 300), 'pastWeek' => $past]), AdReview::schema(), 'low', 1024);
            $advice = AdReview::parse($raw, $cap);
        }

        return response()->json(['issues' => $issues, 'advice' => $advice, 'history' => ['costPerChat' => $past['costPerChat'], 'chats' => $past['chats']]]);
    }

    private function setLaunch(string $id, array $patch): AdLaunch
    {
        return AdLaunch::updateOrCreate(['id' => $id], ['client_id' => $this->client->id] + $patch);
    }

    protected function launch(Request $request): JsonResponse
    {
        $v = TiktokAds::validateLaunch($request->all(), TiktokAds::maxBudget());
        if (! $v['ok']) {
            return response()->json(['error' => $v['error']], 400);
        }
        $input = $v['value'];
        $enabled = $request->input('confirm') === true;
        $cid = $this->client->id;

        // Idempotent on the wizard's launch id: a retry resumes from the last TikTok object created.
        $other = AdLaunch::where('id', $input['launchId'])->value('client_id');
        if ($other && $other !== $cid) {
            return response()->json(['error' => 'Access denied'], 403);
        }
        $prev = $this->loadLaunch($input['launchId']);
        if ($prev?->status === 'launched') {
            return response()->json(['launch' => $prev]);
        }
        if ($prev?->status === 'launching' && $prev->updated_at->diffInSeconds(now(), true) < 120) {
            return response()->json(['error' => 'This campaign is already being launched'], 409);
        }
        $this->setLaunch($input['launchId'], ['status' => 'launching', 'error' => null, 'created_by' => $prev->created_by ?? $request->user()->id, 'params' => $input]);

        try {
            $number = Schema::hasTable('whatsapp_numbers')
                ? DB::table('whatsapp_numbers')->where('id', $input['whatsappNumberId'])->where('client_id', $cid)->where('status', 'connected')->first() : null;
            if (! $number) {
                throw new RuntimeException('The chosen WhatsApp number is not connected');
            }
            $pixelCode = Pixel::ensure($cid)['pixelCode'];
            $pixelId = $this->pixelIdFor($pixelCode);
            $creatives = $this->resolveCreatives($input['mediaIds']); // before creating anything on TikTok
            $origin = trim(explode(',', config('ads.app_origins'))[0]);
            $landingUrl = TiktokAds::goLink($origin, $number->phone_number, $input['message'], $pixelCode);
            $params = $input + ['pixelId' => $pixelId, 'landingUrl' => $landingUrl, 'operation' => $enabled ? 'ENABLE' : 'DISABLE'];
            $adv = $this->account->advertiser_id;

            $campaignId = $prev?->tiktok_campaign_id;
            if (! $campaignId) {
                $campaignId = (string) $this->post('campaign/create/', TiktokAds::campaignBody($adv, $input['name'], $enabled))['campaign_id'];
                $this->setLaunch($input['launchId'], ['tiktok_campaign_id' => $campaignId, 'params' => $params]);
            }
            $adgroupId = $prev?->tiktok_adgroup_id;
            if (! $adgroupId) {
                $adgroupId = (string) $this->post('adgroup/create/', TiktokAds::adGroupBody($adv, $campaignId, $input, $pixelId, $enabled, time()))['adgroup_id'];
                $this->setLaunch($input['launchId'], ['tiktok_adgroup_id' => $adgroupId]);
            }
            $adIds = $prev?->tiktok_ad_ids ?: [];
            if (! $adIds) {
                $a = $this->post('ad/create/', TiktokAds::adBody($adv, $adgroupId, $input + ['creatives' => $creatives, 'landingUrl' => $landingUrl, 'pixelId' => $pixelId, 'enabled' => $enabled]));
                $adIds = array_map('strval', $a['ad_ids'] ?? []);
            }

            return response()->json(['launch' => $this->setLaunch($input['launchId'], ['status' => 'launched', 'tiktok_ad_ids' => $adIds, 'params' => $params, 'error' => null])]);
        } catch (Throwable $e) {
            $message = $this->errorText($e);

            return response()->json(['error' => $message, 'launch' => $this->setLaunch($input['launchId'], ['status' => 'failed', 'error' => $message])], 502);
        }
    }

    private function launchOr404(Request $request): AdLaunch|JsonResponse
    {
        $launch = $this->loadLaunch($request->input('launchId'));

        return $launch?->tiktok_campaign_id ? $launch : response()->json(['error' => 'Launch not found'], 404);
    }

    protected function status(Request $request): JsonResponse
    {
        $launch = $this->launchOr404($request);
        if ($launch instanceof JsonResponse) {
            return $launch;
        }
        $campaign = $this->get('campaign/get/', ['filtering' => ['campaign_ids' => [$launch->tiktok_campaign_id]], 'fields' => ['campaign_id', 'operation_status', 'secondary_status']]);
        $list = $launch->tiktok_adgroup_id
            ? ($this->get('ad/get/', ['filtering' => ['adgroup_ids' => [$launch->tiktok_adgroup_id], 'primary_status' => 'STATUS_ALL'], 'fields' => ['ad_id', 'ad_name', 'secondary_status', 'operation_status']])['list'] ?? [])
            : [];
        $review = $list ? $this->get('ad/review_info/', ['ad_ids' => array_map(fn ($a) => (string) $a['ad_id'], $list)]) : [];
        $c = $campaign['list'][0] ?? null;

        return response()->json(['launch' => $launch, 'campaign' => $c ? ['status' => $c['secondary_status'] ?? null, 'operation' => $c['operation_status'] ?? null] : null,
            'ads' => TiktokAds::reviewSummary($list, $review['ad_review_map'] ?? [])]);
    }

    protected function setStatus(Request $request): JsonResponse
    {
        $launch = $this->launchOr404($request);
        if ($launch instanceof JsonResponse) {
            return $launch;
        }
        $to = ['pause' => 'DISABLE', 'resume' => 'ENABLE', 'delete' => 'DELETE'][$request->input('status')] ?? null;
        if (! $to) {
            return response()->json(['error' => 'status must be pause, resume or delete'], 400);
        }
        if ($to === 'ENABLE' && $request->input('confirm') !== true) {
            return response()->json(['error' => 'Resuming spends budget; confirm it'], 400);
        }
        $this->post('campaign/status/update/', ['campaign_ids' => [$launch->tiktok_campaign_id], 'operation_status' => $to]);
        if ($to === 'ENABLE') {
            // A launch created without confirm has its ad group and ads paused too.
            if ($launch->tiktok_adgroup_id) {
                $this->post('adgroup/status/update/', ['adgroup_ids' => [$launch->tiktok_adgroup_id], 'operation_status' => $to]);
            }
            if ($launch->tiktok_ad_ids) {
                $this->post('ad/status/update/', ['ad_ids' => $launch->tiktok_ad_ids, 'operation_status' => $to]);
            }
        }
        $launch->update(['params' => array_merge($launch->params ?? [], ['operation' => $to])]);

        return response()->json(['launch' => $launch->fresh()]);
    }

    protected function addAds(Request $request): JsonResponse
    {
        $launch = $this->launchOr404($request);
        if ($launch instanceof JsonResponse) {
            return $launch;
        }
        $p = $launch->params ?? [];
        if (! $launch->tiktok_adgroup_id || ! is_string($p['landingUrl'] ?? null) || ! is_string($p['pixelId'] ?? null)) {
            return response()->json(['error' => 'This launch has no ad group to add to'], 400);
        }
        $mediaIds = array_map('strval', (array) $request->input('mediaIds', []));
        $texts = array_values(array_filter(array_map(fn ($t) => trim((string) $t), (array) $request->input('texts', []))));
        if (! $mediaIds || ! $texts) {
            return response()->json(['error' => 'Add a video and an ad text'], 400);
        }
        foreach ($texts as $t) {
            if (mb_strlen($t) > TiktokAds::MAX_AD_TEXT) {
                return response()->json(['error' => 'Ad texts must be '.TiktokAds::MAX_AD_TEXT.' characters or less'], 400);
            }
        }
        if (count($launch->tiktok_ad_ids ?? []) + count($mediaIds) * count($texts) > TiktokAds::MAX_ADS) {
            return response()->json(['error' => 'At most '.TiktokAds::MAX_ADS.' ads per launch'], 400);
        }
        $creatives = $this->resolveCreatives($mediaIds);
        $a = $this->post('ad/create/', TiktokAds::adBody($this->account->advertiser_id, $launch->tiktok_adgroup_id, [
            'name' => (string) ($p['name'] ?? 'WOB'), 'creatives' => $creatives, 'texts' => $texts, 'identity' => $p['identity'] ?? [],
            'landingUrl' => $p['landingUrl'], 'pixelId' => $p['pixelId'], 'cta' => (string) ($p['cta'] ?? 'CONTACT_US'), 'enabled' => $request->input('confirm') === true,
        ]));
        $launch->update(['tiktok_ad_ids' => [...($launch->tiktok_ad_ids ?? []), ...array_map('strval', $a['ad_ids'] ?? [])]]);

        return response()->json(['launch' => $launch->fresh()]);
    }
}
