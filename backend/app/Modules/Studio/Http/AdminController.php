<?php

namespace App\Modules\Studio\Http;

use App\Modules\Studio\Access;
use App\Modules\Studio\Credits;
use App\Modules\Studio\Reviews;
use App\Modules\Studio\StudioException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

// Platform-admin only (config studio.platform_admins): review queue, credit grants, plans, limits, provider costs, usage report.
class AdminController
{
    private function admin(Request $r): string
    {
        Access::requirePlatformAdmin($r->user());

        return $r->user()->id;
    }

    public function reviews(Request $r): JsonResponse
    {
        $this->admin($r);

        return response()->json(DB::table('studio_reviews')->where('status', $r->query('status', 'pending'))->orderBy('created_at')->limit(200)->get());
    }

    /** Pending reviews with everything the review page shows (posts, agency names, settings, brands, assets). */
    public function reviewQueue(Request $r): JsonResponse
    {
        $this->admin($r);
        $reviews = DB::table('studio_reviews')->where('status', 'pending')->orderBy('created_at')->limit(500)->get(['id', 'agency_id', 'post_id', 'created_at']);
        $posts = DB::table('studio_posts')->whereIn('id', $reviews->pluck('post_id'))->get(['id', 'brand_id', 'title', 'caption', 'hashtags', 'headline', 'cta', 'asset_ids'])
            ->map(fn ($p) => (object) array_merge((array) $p, ['hashtags' => json_decode($p->hashtags, true), 'asset_ids' => json_decode($p->asset_ids, true)]));
        $assetIds = $posts->flatMap(fn ($p) => $p->asset_ids)->unique()->values();

        return response()->json([
            'reviews' => $reviews, 'posts' => $posts,
            'agencies' => DB::table('agencies')->whereIn('id', $reviews->pluck('agency_id'))->get(['id', 'name']),
            'settings' => DB::table('studio_settings')->whereIn('agency_id', $reviews->pluck('agency_id'))->get(['agency_id', 'reviewed']),
            'brands' => DB::table('studio_brands')->whereIn('id', $posts->pluck('brand_id'))->get(['id', 'colors', 'logo_path'])->map(fn ($b) => (object) array_merge((array) $b, ['colors' => json_decode($b->colors, true)])),
            'assets' => DB::table('studio_assets')->whereIn('id', $assetIds)->get(['id', 'storage_path']),
        ]);
    }

    /** Customers page: studio credit balance per agency and review settings. */
    public function overview(Request $r): JsonResponse
    {
        $this->admin($r);

        return response()->json([
            'balances' => DB::table('studio_credit_entries')->groupBy('agency_id')->selectRaw('agency_id, sum(delta)::int as balance')->get(),
            'settings' => DB::table('studio_settings')->get(['agency_id', 'reviewed', 'review_sample_pct']),
            'agency_modules' => DB::table('agency_modules')->get(['agency_id', 'module_id', 'status', 'plan_id']), // every customer, for the Customers table
        ]);
    }

    public function decide(Request $r, string $id): JsonResponse
    {
        Reviews::decide($id, (string) $r->input('decision'), $r->input('note'), $this->admin($r));

        return response()->json(['ok' => true]);
    }

    public function grant(Request $r): JsonResponse
    {
        $by = $this->admin($r);
        $v = $r->validate(['agencyId' => 'required|uuid|exists:agencies,id', 'amount' => 'required|integer', 'reason' => 'required|string']);
        Credits::grant($v['agencyId'], $v['amount'], $v['reason'], $by);

        return response()->json(['balance' => Credits::balance($v['agencyId'])]);
    }

    public function setSettings(Request $r, string $agency): JsonResponse
    {
        $this->admin($r);
        $v = $r->validate(['reviewed' => 'required|boolean', 'review_sample_pct' => 'required|integer|between:0,100']);
        DB::table('studio_settings')->upsert(['agency_id' => $agency] + $v, ['agency_id'], ['reviewed', 'review_sample_pct']);

        return response()->json(['ok' => true]);
    }

    /** Credits included every month in a Studio plan (module_plans.monthly_credits); 0 = none. */
    public function setPlanCredits(Request $r, string $plan): JsonResponse
    {
        $this->admin($r);
        $v = $r->validate(['monthly_credits' => 'required|integer|min:0']);

        return response()->json(['ok' => DB::table('module_plans')->where('id', $plan)->update($v) === 1]);
    }

    public function setLimit(Request $r, string $agency): JsonResponse
    {
        $this->admin($r);
        $v = $r->validate(['daily_credit_cap' => 'required|integer|min:0']);
        DB::table('studio_limits')->upsert(['id' => (string) \Illuminate\Support\Str::uuid(), 'agency_id' => $agency] + $v, ['agency_id'], ['daily_credit_cap']);

        return response()->json(['ok' => true]);
    }

    public function providerCosts(Request $r): JsonResponse
    {
        $this->admin($r);

        return response()->json(DB::table('studio_provider_costs')->orderBy('kind')->orderBy('quality')->get());
    }

    public function setProviderCost(Request $r): JsonResponse
    {
        $this->admin($r);
        $v = $r->validate(['kind' => ['required', Rule::in(['strategy', 'image', 'carousel', 'video', 'ugc'])], 'quality' => ['required', Rule::in(['fast', 'best'])],
            'provider' => 'required|string|max:100', 'unit' => 'required|string|max:50', 'unit_cost_usd' => 'required|numeric|min:0']);
        DB::table('studio_provider_costs')->upsert($v + ['updated_at' => now()], ['kind', 'quality', 'provider'], ['unit', 'unit_cost_usd', 'updated_at']);

        return response()->json(['ok' => true]);
    }

    public function deleteProviderCost(Request $r): JsonResponse
    {
        $this->admin($r);
        $v = $r->validate(['kind' => 'required|string', 'quality' => 'required|string', 'provider' => 'required|string']);
        DB::table('studio_provider_costs')->where($v)->delete();

        return response()->json(['ok' => true]);
    }

    /** admin_studio_usage(from, to): one row per agency with Studio or any job in range. Dates are UTC, `to` inclusive. */
    public function usage(Request $r): JsonResponse
    {
        $this->admin($r);
        $v = $r->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        if (strtotime($v['to']) - strtotime($v['from']) > 366 * 86400) {
            throw new StudioException('bad_request');
        }
        $rows = DB::select(<<<'SQL'
            with j as (
              select agency_id ag, kind kd, status st, count(*)::int n from studio_jobs
              where created_at >= ?::date::timestamptz and created_at < (?::date + 1)::timestamptz group by 1, 2, 3
            ), jk as (
              select k.ag, jsonb_object_agg(k.kd, k.sts) jobs, sum(k.total)::int total, sum(k.failed)::int failed from (
                select ag, kd, jsonb_object_agg(st, n) sts, sum(n) total, coalesce(sum(n) filter (where st = 'failed'), 0) failed from j group by 1, 2
              ) k group by 1
            ), cr as (
              select agency_id ag,
                coalesce(-sum(delta) filter (where created_at >= ?::date::timestamptz and created_at < (?::date + 1)::timestamptz), 0)::int used,
                coalesce(-sum(delta) filter (where created_at >= date_trunc('day', now() at time zone 'UTC') at time zone 'UTC'), 0)::int today
              from studio_credit_entries where reason in ('reserve', 'refund') group by 1
            ), co as (
              select sj.agency_id ag, sum(c.cost_usd) cost from studio_job_costs c join studio_jobs sj on sj.id = c.job_id
              where sj.created_at >= ?::date::timestamptz and sj.created_at < (?::date + 1)::timestamptz group by 1
            )
            select a.id agency_id, a.name agency_name, coalesce(jk.jobs, '{}'::jsonb) jobs, coalesce(jk.total, 0) jobs_total, coalesce(jk.failed, 0) jobs_failed,
                   coalesce(cr.used, 0) credits_used, coalesce(co.cost, 0)::numeric cost_usd, coalesce(mp.price_usd, 0)::numeric plan_price_usd,
                   coalesce(cr.today, 0) today_credits,
                   coalesce(l.daily_credit_cap, (select daily_credit_cap from studio_limits where agency_id is null)) daily_cap
            from agencies a
            left join agency_modules am on am.agency_id = a.id and am.module_id = 'studio' and am.status <> 'off'
            left join module_plans mp on mp.id = am.plan_id
            left join studio_limits l on l.agency_id = a.id
            left join jk on jk.ag = a.id left join cr on cr.ag = a.id left join co on co.ag = a.id
            where am.agency_id is not null or jk.ag is not null
            order by a.name
            SQL, [$v['from'], $v['to'], $v['from'], $v['to'], $v['from'], $v['to']]);

        return response()->json(array_map(fn ($x) => ['jobs' => json_decode($x->jobs, true)] + (array) $x, $rows));
    }
}


