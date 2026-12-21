<?php

namespace App\Modules\Ads\Support;

// Pure request builders and validation for the AI campaign launcher. Shapes follow what was proven live on a TikTok
// lead-generation account: website conversions optimized for the pixel's FORM event, landing on WOB's /go bridge.
class TiktokAds
{
    public const MIN_DAILY_BUDGET = 20;

    public const MAX_DAILY_BUDGET = 500; // safety cap; LAUNCH_MAX_DAILY_BUDGET raises it

    public const MAX_AD_TEXT = 100;

    public const MAX_ADS = 20;

    public const CTAS = ['CONTACT_US', 'LEARN_MORE', 'SHOP_NOW', 'ORDER_NOW', 'BOOK_NOW', 'GET_QUOTE', 'SIGN_UP', 'APPLY_NOW'];

    public const GENDERS = ['GENDER_UNLIMITED', 'GENDER_MALE', 'GENDER_FEMALE'];

    // 13-17 is never targeted: these ads collect contact details.
    private const AGE_BUCKETS = [['AGE_18_24', 18, 24], ['AGE_25_34', 25, 34], ['AGE_35_44', 35, 44], ['AGE_45_54', 45, 54], ['AGE_55_100', 55, 100]];

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public static function maxBudget(): int
    {
        return (int) config('ads.launch_max_daily_budget') ?: self::MAX_DAILY_BUDGET;
    }

    private static function str($v): string
    {
        return is_string($v) ? trim($v) : '';
    }

    private static function strList($v): array
    {
        return is_array($v) ? array_values(array_filter(array_map([self::class, 'str'], $v), fn ($s) => $s !== '')) : [];
    }

    public static function ageGroups(int $min, int $max): array
    {
        return array_values(array_map(fn ($b) => $b[0], array_filter(self::AGE_BUCKETS, fn ($b) => $b[2] >= $min && $b[1] <= $max)));
    }

    /** @return array{ok: bool, error?: string, value?: array} */
    public static function validateLaunch(array $b, ?int $maxBudget = null): array
    {
        $maxBudget ??= self::MAX_DAILY_BUDGET;
        $fail = fn (string $e) => ['ok' => false, 'error' => $e];
        $launchId = self::str($b['launchId'] ?? null);
        if (! preg_match(self::UUID, $launchId)) {
            return $fail('launchId must be a UUID');
        }
        $name = mb_substr(self::str($b['name'] ?? null), 0, 100);
        if ($name === '') {
            return $fail('Campaign name is required');
        }
        $locationIds = array_values(array_filter(self::strList($b['locationIds'] ?? null), fn ($id) => preg_match('/^\d{1,20}$/', $id)));
        if (! $locationIds) {
            return $fail('Choose at least one location');
        }
        $ageMin = (float) ($b['ageMin'] ?? 18);
        $ageMax = (float) ($b['ageMax'] ?? 100);
        if (! ($ageMin >= 18 && $ageMax <= 100 && $ageMin <= $ageMax)) {
            return $fail('Age must be 18 or older');
        }
        $gender = self::str($b['gender'] ?? null);
        if (! in_array($gender, self::GENDERS, true)) {
            return $fail('Invalid gender');
        }
        $budget = $b['dailyBudget'] ?? null;
        if (! is_numeric($budget) || $budget < self::MIN_DAILY_BUDGET) {
            return $fail('Daily budget must be at least '.self::MIN_DAILY_BUDGET);
        }
        if ($budget > $maxBudget) {
            return $fail("Daily budget is capped at {$maxBudget}");
        }
        $startAt = self::str($b['startAt'] ?? null) ?: null;
        if ($startAt && strtotime($startAt) === false) {
            return $fail('Invalid start time');
        }
        $numberId = self::str($b['whatsappNumberId'] ?? null);
        if (! preg_match(self::UUID, $numberId)) {
            return $fail('Choose a WhatsApp number');
        }
        $message = mb_substr(self::str($b['message'] ?? null), 0, 300);
        if ($message === '') {
            return $fail('The WhatsApp message is required');
        }
        $cta = self::str($b['cta'] ?? null);
        if (! in_array($cta, self::CTAS, true)) {
            return $fail('Invalid call to action');
        }
        $mediaIds = array_values(array_unique(self::strList($b['mediaIds'] ?? null)));
        if (! $mediaIds) {
            return $fail('Add at least one video or image');
        }
        $texts = array_values(array_unique(self::strList($b['texts'] ?? null)));
        if (! $texts) {
            return $fail('Add at least one ad text');
        }
        foreach ($texts as $t) {
            if (mb_strlen($t) > self::MAX_AD_TEXT) {
                return $fail('Ad texts must be '.self::MAX_AD_TEXT.' characters or less');
            }
        }
        if (count($mediaIds) * count($texts) > self::MAX_ADS) {
            return $fail('At most '.self::MAX_ADS.' ads per launch');
        }
        $id = is_array($b['identity'] ?? null) ? $b['identity'] : [];
        $identity = ['id' => self::str($id['id'] ?? null), 'type' => self::str($id['type'] ?? null), 'bcId' => self::str($id['bcId'] ?? null) ?: null];
        if ($identity['id'] === '' || $identity['type'] === '') {
            return $fail('Choose the TikTok account the ads run from');
        }

        return ['ok' => true, 'value' => [
            'launchId' => $launchId, 'name' => $name, 'locationIds' => $locationIds, 'ageMin' => (int) $ageMin, 'ageMax' => (int) $ageMax,
            'gender' => $gender, 'dailyBudget' => $budget + 0, 'startAt' => $startAt, 'whatsappNumberId' => $numberId, 'message' => $message,
            'cta' => $cta, 'mediaIds' => $mediaIds, 'texts' => $texts, 'identity' => $identity,
        ]];
    }

    /** TikTok wants "YYYY-MM-DD HH:MM:SS" UTC; a past or missing start means now (+2 min of slack). */
    public static function scheduleTime(?string $startAt, int $now): string
    {
        $at = $startAt ? strtotime($startAt) : $now;

        return gmdate('Y-m-d H:i:s', $at < $now + 120 ? $now + 120 : $at);
    }

    /** WOB's /go bridge. TikTok fills __CAMPAIGN_ID__ and appends ttclid. */
    public static function goLink(string $origin, string $phone, string $text, ?string $pixelCode = null): string
    {
        $q = http_build_query(['to' => preg_replace('/\D/', '', $phone), 'text' => $text] + ($pixelCode ? ['px' => $pixelCode] : []));

        return rtrim($origin, '/')."/go?{$q}&cid=__CAMPAIGN_ID__";
    }

    private static function status(bool $enabled): string
    {
        return $enabled ? 'ENABLE' : 'DISABLE';
    }

    public static function campaignBody(string $advertiserId, string $name, bool $enabled): array
    {
        return ['advertiser_id' => $advertiserId, 'campaign_name' => $name, 'objective_type' => 'LEAD_GENERATION', 'budget_mode' => 'BUDGET_MODE_INFINITE', 'operation_status' => self::status($enabled)];
    }

    public static function adGroupBody(string $advertiserId, string $campaignId, array $in, string $pixelId, bool $enabled, int $now): array
    {
        return [
            'advertiser_id' => $advertiserId, 'campaign_id' => $campaignId, 'adgroup_name' => $in['name'],
            'promotion_type' => 'LEAD_GENERATION', 'promotion_target_type' => 'EXTERNAL_WEBSITE', 'optimization_goal' => 'CONVERT',
            'pixel_id' => $pixelId, 'optimization_event' => 'FORM', 'billing_event' => 'OCPM', 'bid_type' => 'BID_TYPE_NO_BID',
            'pacing' => 'PACING_MODE_SMOOTH', // TikTok rejects the default (accelerated) with no-bid on this objective
            'placement_type' => 'PLACEMENT_TYPE_NORMAL', 'placements' => ['PLACEMENT_TIKTOK'], 'location_ids' => $in['locationIds'],
            'age_groups' => self::ageGroups($in['ageMin'], $in['ageMax']), 'gender' => $in['gender'],
            'budget_mode' => 'BUDGET_MODE_DAY', 'budget' => $in['dailyBudget'], 'schedule_type' => 'SCHEDULE_FROM_NOW',
            'schedule_start_time' => self::scheduleTime($in['startAt'], $now), 'operation_status' => self::status($enabled),
        ];
    }

    /** One ad per creative x text, named so the user can tell them apart in TikTok Ads Manager. */
    public static function adBody(string $advertiserId, string $adgroupId, array $o): array
    {
        $ads = [];
        foreach ($o['creatives'] as $ci => $c) {
            foreach ($o['texts'] as $ti => $text) {
                $ads[] = [
                    'ad_name' => mb_substr($o['name'].' - '.($ci + 1).'.'.($ti + 1), 0, 512),
                    'ad_format' => 'SINGLE_VIDEO', // the TikTok placement only runs video (images serve as the cover)
                ] + (! empty($c['tiktokItemId']) ? ['tiktok_item_id' => $c['tiktokItemId']] : ['video_id' => $c['videoId'] ?? null, 'image_ids' => $c['imageIds'] ?? []]) + [
                    'ad_text' => $text, 'call_to_action' => $o['cta'], 'landing_page_url' => $o['landingUrl'],
                    'identity_type' => $o['identity']['type'], 'identity_id' => $o['identity']['id'],
                ] + (! empty($o['identity']['bcId']) ? ['identity_authorized_bc_id' => $o['identity']['bcId']] : []) + [
                    'tracking_pixel_id' => (string) $o['pixelId'], // a string: pixel ids exceed safe integers
                    'operation_status' => self::status($o['enabled']),
                ];
            }
        }

        return ['advertiser_id' => $advertiserId, 'adgroup_id' => $adgroupId, 'creatives' => $ads];
    }

    /** Parses and clamps the model's suggestion; null when nothing usable came back. */
    public static function parseSuggestion(?string $raw): ?array
    {
        $d = json_decode($raw ?? '', true);
        if (! is_array($d)) {
            return null;
        }
        $texts = array_slice(array_values(array_filter(self::strList($d['texts'] ?? null), fn ($t) => mb_strlen($t) <= self::MAX_AD_TEXT)), 0, 3);
        $message = mb_substr(self::str($d['message'] ?? null), 0, 300);
        if (! $texts || $message === '') {
            return null;
        }
        $code = strtoupper(self::str($d['country_code'] ?? null));
        $lo = max(18, min(100, (int) round((float) ($d['age_min'] ?? 0)) ?: 18));
        $hi = max($lo, min(100, (int) round((float) ($d['age_max'] ?? 0)) ?: 100));
        $budget = $d['daily_budget'] ?? null;

        return [
            'texts' => $texts, 'message' => $message, 'countryCode' => preg_match('/^[A-Z]{2}$/', $code) ? $code : null,
            'ageMin' => $lo, 'ageMax' => $hi,
            'gender' => in_array(self::str($d['gender'] ?? null), self::GENDERS, true) ? self::str($d['gender']) : 'GENDER_UNLIMITED',
            'dailyBudget' => is_numeric($budget) && $budget >= self::MIN_DAILY_BUDGET && $budget <= self::MAX_DAILY_BUDGET ? (int) round($budget) : null,
            'cta' => in_array(self::str($d['cta'] ?? null), self::CTAS, true) ? self::str($d['cta']) : null,
            'rationale' => mb_substr(self::str($d['rationale'] ?? null), 0, 500),
        ];
    }

    public static function suggestionSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'texts' => ['type' => 'array', 'items' => ['type' => 'string']], 'message' => ['type' => 'string'],
                'country_code' => ['type' => 'string'], 'age_min' => ['type' => 'integer'], 'age_max' => ['type' => 'integer'],
                'gender' => ['type' => 'string', 'enum' => self::GENDERS], 'daily_budget' => ['type' => 'number'],
                'cta' => ['type' => 'string', 'enum' => self::CTAS], 'rationale' => ['type' => 'string'],
            ],
            'required' => ['texts', 'message', 'country_code', 'age_min', 'age_max', 'gender', 'daily_budget', 'cta', 'rationale'],
            'additionalProperties' => false,
        ];
    }

    /** Joins ad/get rows with ad/review_info's map into one review line per ad. */
    public static function reviewSummary(array $ads, array $reviewMap): array
    {
        return array_map(function ($ad) use ($reviewMap) {
            $id = (string) ($ad['ad_id'] ?? '');
            $r = $reviewMap[$id] ?? [];
            $reasons = [];
            foreach (is_array($r['reject_info'] ?? null) ? $r['reject_info'] : [] as $info) {
                foreach ([self::str($info['reason'] ?? null), self::str($info['suggestion'] ?? null)] as $s) {
                    if ($s !== '') {
                        $reasons[] = $s;
                    }
                }
            }

            return [
                'adId' => $id, 'name' => is_string($ad['ad_name'] ?? null) ? $ad['ad_name'] : null,
                'status' => is_string($ad['secondary_status'] ?? null) ? $ad['secondary_status'] : null,
                'approved' => is_bool($r['is_approved'] ?? null) ? $r['is_approved'] : null, 'reasons' => $reasons,
            ];
        }, $ads);
    }
}
