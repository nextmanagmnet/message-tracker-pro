<?php

namespace App\Modules\Studio;

use App\Modules\Studio\Models\StudioRow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// The only way credits move (port of studio_reserve_credits / studio_refund_job / studio_grant_credits /
// studio_fail_stale_jobs / studio_monthly_grants). The DB backs it up: append-only ledger, one reserve and one refund
// per job, refund = reserved amount of a failed job, no overdraft (see the studio_credit_entries triggers).
class Credits
{
    public static function balance(string $agency): int
    {
        return (int) DB::table('studio_credit_entries')->where('agency_id', $agency)->sum('delta');
    }

    public static function cost(string $kind, string $quality): ?int
    {
        return DB::table('studio_credit_costs')->where(compact('kind', 'quality'))->value('credits');
    }

    /** Creates a queued job and its negative 'reserve' entry in one transaction. Returns the job id. */
    public static function reserve(string $agency, string $kind, string $quality, array $input, ?string $userId): string
    {
        $cost = self::cost($kind, $quality) ?? throw new StudioException('bad_request');
        if (strlen(json_encode($input)) > 100000) {
            throw new StudioException('bad_request');
        }

        return DB::transaction(function () use ($agency, $kind, $quality, $input, $userId, $cost) {
            // Serialise per agency so two parallel requests cannot both pass the balance/cap checks.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['studio_credits:'.$agency]);
            if (self::balance($agency) < $cost) {
                throw new StudioException('no_credits');
            }
            $cap = DB::table('studio_limits')->where('agency_id', $agency)->value('daily_credit_cap')
                ?? DB::table('studio_limits')->whereNull('agency_id')->value('daily_credit_cap');
            $spent = -(int) DB::table('studio_credit_entries')->where('agency_id', $agency)->whereIn('reason', ['reserve', 'refund'])
                ->where('created_at', '>=', now('UTC')->startOfDay())->sum('delta');
            if ($cap !== null && $spent + $cost > $cap) {
                throw new StudioException('daily_cap');
            }
            $job = StudioRow::t('studio_jobs')->create([
                'agency_id' => $agency, 'kind' => $kind, 'quality' => $quality, 'input' => $input,
                'credits_reserved' => $cost, 'created_by' => $userId, 'status' => 'queued', 'created_at' => now(),
            ]);
            DB::table('studio_credit_entries')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'agency_id' => $agency, 'delta' => -$cost,
                'reason' => 'reserve', 'job_id' => $job->id, 'note' => $kind.'/'.$quality, 'created_at' => now(),
            ]);

            return $job->id;
        });
    }

    /** A job without credits (autopilot drafts are free, as in the Supabase cron). */
    public static function freeJob(string $agency, string $kind, string $quality, array $input): string
    {
        return StudioRow::t('studio_jobs')->create([
            'agency_id' => $agency, 'kind' => $kind, 'quality' => $quality, 'input' => $input,
            'credits_reserved' => 0, 'status' => 'queued', 'created_at' => now(),
        ])->id;
    }

    /** Marks a job failed and gives its credits back once. True if credits were refunded by this call. */
    public static function fail(string $jobId, string $error = 'generation failed'): bool
    {
        return DB::transaction(function () use ($jobId, $error) {
            $job = DB::table('studio_jobs')->where('id', $jobId)->lockForUpdate()->first();
            if (! $job || $job->status === 'done') {
                return false;
            }
            DB::table('studio_jobs')->where('id', $jobId)->update(['status' => 'failed', 'error' => $error, 'finished_at' => now()]);

            return self::refund($jobId);
        });
    }

    /** Refunds a FAILED job, at most once. False when nothing was refunded. */
    public static function refund(string $jobId): bool
    {
        $job = DB::table('studio_jobs')->where('id', $jobId)->first();
        if (! $job || $job->status !== 'failed' || $job->credits_reserved <= 0) {
            return false;
        }

        return DB::affectingStatement(
            "insert into studio_credit_entries (id, agency_id, delta, reason, job_id, note, created_at)
             values (gen_random_uuid(), ?, ?, 'refund', ?, 'job failed', now()) on conflict do nothing",
            [$job->agency_id, $job->credits_reserved, $jobId],
        ) === 1;
    }

    /** Platform admin grant. plan_grant/purchase must be positive; adjustment may be negative (but never overdraws). */
    public static function grant(string $agency, int $amount, string $reason, string $by): void
    {
        if (! in_array($reason, ['plan_grant', 'purchase', 'adjustment'], true) || $amount === 0 || ($reason !== 'adjustment' && $amount < 0)) {
            throw new StudioException('bad_request');
        }
        try {
            DB::table('studio_credit_entries')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'agency_id' => $agency, 'delta' => $amount,
                'reason' => $reason, 'note' => 'granted by '.$by, 'created_at' => now(),
            ]);
        } catch (QueryException $e) {
            throw str_contains($e->getMessage(), 'STUDIO_NO_CREDITS') ? new StudioException('no_credits') : $e;
        }
    }

    /** Jobs stuck queued/running too long are failed and refunded. Returns how many were refunded. */
    public static function failStale(int $minutes = 15): int
    {
        $n = 0;
        $ids = DB::table('studio_jobs')->whereIn('status', ['queued', 'running'])
            ->where('created_at', '<', now()->subMinutes(max($minutes, 5)))->pluck('id');
        foreach ($ids as $id) {
            $n += self::fail($id, 'timed out') ? 1 : 0;
        }

        return $n;
    }

    /** Monthly plan credits, once per (agency, month) however often this runs. Returns agencies granted by this call. */
    public static function monthlyGrants(?string $period = null): int
    {
        $period = \Illuminate\Support\Carbon::parse($period ?? now())->startOfMonth()->toDateString();
        $rows = DB::select(
            "with granted as (
               insert into studio_plan_grants (agency_id, period, plan_id, credits)
               select am.agency_id, ?::date, p.id, p.monthly_credits from agency_modules am join module_plans p on p.id = am.plan_id
               where am.module_id = 'studio' and am.status <> 'off' and p.monthly_credits > 0
               on conflict (agency_id, period) do nothing returning agency_id, plan_id, credits
             ), ledger as (
               insert into studio_credit_entries (id, agency_id, delta, reason, note, created_at)
               select gen_random_uuid(), agency_id, credits, 'plan_grant', left('monthly ' || to_char(?::date, 'YYYY-MM') || ' ' || plan_id, 500), now() from granted
               returning 1
             ) select count(*) as n from ledger",
            [$period, $period],
        );

        return (int) $rows[0]->n;
    }
}

