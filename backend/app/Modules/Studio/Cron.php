<?php

namespace App\Modules\Studio;

use App\Modules\Studio\Ai\Llm;
use App\Modules\Studio\Ai\Week;
use App\Modules\Studio\Jobs\RunStudioJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// The studio-cron actions, run by the Laravel scheduler (see StudioServiceProvider). Never approves or posts anything.
class Cron
{
    /** Per run, so one run stays short; the hourly schedule picks up the rest. */
    private const AUTOPILOT_PER_RUN = 5;

    /** ponytail: the Meta/TikTok publishers are not built (as in Supabase), so every post goes the download way. */
    private const APP_APPROVED = false;

    /** Next week's DRAFTS for ready brands with a strategy and no posts that week. Free (no credits), queued per brand. */
    public static function autopilot(): array
    {
        if (! Llm::available()) {
            return ['skipped' => 'no_llm'];
        }
        $week = Week::nextWeekStart(now());
        $due = DB::table('studio_brands as b')->where('b.status', 'ready')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('studio_strategies as s')->whereColumn('s.brand_id', 'b.id')->whereRaw("jsonb_exists(s.content, 'calendar')"))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('studio_posts as p')->whereColumn('p.brand_id', 'b.id')->where('p.week_start', $week))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('studio_jobs as j')->whereColumn('j.agency_id', 'b.agency_id')->whereRaw("j.input->>'task' = 'week' and j.input->>'brandId' = b.id::text and j.input->>'weekStart' = ?", [$week])->whereIn('j.status', ['queued', 'running']))
            ->get(['b.id', 'b.agency_id']);
        foreach ($due->take(self::AUTOPILOT_PER_RUN) as $b) {
            RunStudioJob::dispatch(Credits::freeJob($b->agency_id, 'strategy', 'fast', ['task' => 'week', 'brandId' => $b->id, 'weekStart' => $week, 'language' => 'ar', 'count' => 5]));
        }

        return ['weekStart' => $week, 'queued' => min($due->count(), self::AUTOPILOT_PER_RUN), 'remaining' => max($due->count() - self::AUTOPILOT_PER_RUN, 0), 'charged' => false];
    }

    /** Approved posts whose time passed: record a 'ready_to_post' note once so the owner gets the download. Nothing is marked posted. */
    public static function publish(): array
    {
        $now = now();
        $posts = DB::table('studio_posts')->whereIn('status', ['approved', 'scheduled'])->where('scheduled_for', '<=', $now)->whereNull('external_post_id')
            ->orderBy('scheduled_for')->limit(200)->get(['id', 'agency_id', 'status', 'scheduled_for', 'external_post_id', 'platform']);
        if ($posts->isEmpty()) {
            return ['checked' => 0, 'noted' => 0];
        }
        // Never select token_encrypted: the download path needs no token.
        $accounts = DB::table('studio_social_accounts')->whereIn('agency_id', $posts->pluck('agency_id')->unique())->get(['id', 'agency_id', 'platform', 'status']);
        $notes = DB::table('studio_post_events')->whereIn('post_id', $posts->pluck('id'))->whereNotNull('note')->get(['post_id', 'note'])->groupBy('post_id');
        $noted = 0;
        foreach ($posts as $p) {
            $d = Publishing::decide($p, Publishing::pickAccount($accounts, $p->agency_id, $p->platform), self::APP_APPROVED, ($notes[$p->id] ?? collect())->pluck('note')->all(), Carbon::instance($now));
            if ($d['action'] === 'note') {
                Posts::event($p->id, $p->agency_id, $p->status, $p->status, $d['note'], null);
                $noted++;
            }
        }

        return ['checked' => $posts->count(), 'noted' => $noted];
    }

    public static function stale(): array
    {
        return ['count' => Credits::failStale(15)];
    }

    public static function grants(): array
    {
        return ['count' => Credits::monthlyGrants()];
    }
}

