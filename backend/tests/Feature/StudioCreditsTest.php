<?php

namespace Tests\Feature;

use App\Modules\Studio\Credits;
use App\Modules\Studio\JobRunner;
use App\Modules\Studio\StudioException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class StudioCreditsTest extends StudioTestCase
{
    private function reserve(string $kind = 'image', string $q = 'fast'): string
    {
        return Credits::reserve($this->agency->id, $kind, $q, ['x' => 1], $this->owner->id);
    }

    public function test_reserve_creates_queued_job_and_debits_once(): void
    {
        $this->credits(10);
        $job = $this->reserve(); // image/fast = 2
        $this->assertSame(8, $this->balance());
        $this->assertSame('queued', DB::table('studio_jobs')->where('id', $job)->value('status'));
        $this->assertSame(1, DB::table('studio_credit_entries')->where(['job_id' => $job, 'reason' => 'reserve'])->count());
    }

    public function test_cannot_spend_more_than_balance_double_spend(): void
    {
        $this->credits(3);
        $this->reserve(); // 2 of 3
        try {
            $this->reserve(); // would need 2, only 1 left
            $this->fail('second reserve must be refused');
        } catch (StudioException $e) {
            $this->assertSame('no_credits', $e->codeName);
        }
        $this->assertSame(1, $this->balance());
        $this->assertSame(1, DB::table('studio_jobs')->count());
    }

    public function test_database_refuses_overdraft_even_without_the_class(): void
    {
        $this->credits(1);
        $this->expectException(QueryException::class);
        DB::table('studio_credit_entries')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'agency_id' => $this->agency->id, 'delta' => -5, 'reason' => 'adjustment']);
    }

    public function test_refund_once_only(): void
    {
        $this->credits(10);
        $job = $this->reserve(); // 2
        $this->assertFalse(Credits::refund($job), 'a job that is not failed is never refunded');
        $this->assertTrue(Credits::fail($job));
        $this->assertSame(10, $this->balance());
        $this->assertFalse(Credits::fail($job));
        $this->assertFalse(Credits::refund($job));
        $this->assertSame(10, $this->balance());
        $this->assertSame(1, DB::table('studio_credit_entries')->where(['job_id' => $job, 'reason' => 'refund'])->count());
    }

    public function test_database_blocks_duplicate_refund_wrong_amount_and_refund_of_a_live_job(): void
    {
        $this->credits(10);
        $job = $this->reserve();
        $try = function (int $delta): ?string {
            try {
                DB::transaction(fn () => DB::table('studio_credit_entries')->insert($this->refundRow($delta)));

                return null;
            } catch (QueryException $e) {
                return $e->getMessage();
            }
        };
        $this->jobId = $job;
        $this->assertStringContainsString('STUDIO_BAD_REFUND', $try(2), 'job still queued');
        DB::table('studio_jobs')->where('id', $job)->update(['status' => 'failed']);
        $this->assertStringContainsString('STUDIO_BAD_REFUND', $try(5), 'wrong amount');
        $this->assertNull($try(2));
        $this->assertNotNull($try(2), 'second refund of the same job');
        $this->assertSame(10, $this->balance());
    }

    private ?string $jobId = null;

    private function refundRow(int $delta): array
    {
        return ['id' => (string) \Illuminate\Support\Str::uuid(), 'agency_id' => $this->agency->id, 'delta' => $delta, 'reason' => 'refund', 'job_id' => $this->jobId];
    }

    public function test_ledger_is_append_only(): void
    {
        $this->credits(5);
        $this->expectException(QueryException::class);
        DB::table('studio_credit_entries')->update(['delta' => 999]);
    }

    public function test_daily_cap_counts_net_spend(): void
    {
        $this->credits(100);
        DB::table('studio_limits')->whereNull('agency_id')->update(['daily_credit_cap' => 4]);
        $a = $this->reserve(); // 2
        $this->reserve();      // 4 total
        try {
            $this->reserve();
            $this->fail('cap');
        } catch (StudioException $e) {
            $this->assertSame('daily_cap', $e->codeName);
        }
        Credits::fail($a); // a refund frees room
        $this->reserve();
        $this->assertSame(100 - 4, $this->balance());
    }

    public function test_monthly_grants_run_any_number_of_times_once_per_month(): void
    {
        DB::table('modules')->insertOrIgnore(['id' => 'studio', 'name' => 'Studio']);
        DB::table('module_plans')->insert(['id' => 'studio-basic', 'module_id' => 'studio', 'name' => 'Basic', 'price_usd' => 10, 'monthly_credits' => 50]);
        DB::table('agency_modules')->insert(['agency_id' => $this->agency->id, 'module_id' => 'studio', 'plan_id' => 'studio-basic', 'status' => 'active']);
        DB::table('agency_modules')->insert(['agency_id' => $this->otherAgency->id, 'module_id' => 'studio', 'plan_id' => 'studio-basic', 'status' => 'off']);

        $this->assertSame(1, Credits::monthlyGrants('2026-12-15'));
        $this->assertSame(0, Credits::monthlyGrants('2026-12-01'));
        $this->assertSame(0, Credits::monthlyGrants('2026-12-31'));
        $this->assertSame(50, $this->balance());
        $this->assertSame(0, $this->balance($this->otherAgency));
        $this->assertSame(1, Credits::monthlyGrants('2027-01-02'));
        $this->assertSame(100, $this->balance());
    }

    public function test_stale_jobs_are_failed_and_refunded_once(): void
    {
        $this->credits(10);
        $job = $this->reserve();
        DB::table('studio_jobs')->where('id', $job)->update(['created_at' => now()->subMinutes(30)]);
        $this->assertSame(1, Credits::failStale());
        $this->assertSame(0, Credits::failStale());
        $this->assertSame(10, $this->balance());
        // a worker finishing later must not resurrect it or double anything
        JobRunner::run($job);
        $this->assertSame('failed', DB::table('studio_jobs')->where('id', $job)->value('status'));
        $this->assertSame(10, $this->balance());
    }

    public function test_grant_rules(): void
    {
        foreach ([['purchase', -5], ['plan_grant', 0], ['refund', 5], ['nonsense', 5]] as [$reason, $n]) {
            try {
                Credits::grant($this->agency->id, $n, $reason, 'x');
                $this->fail("$reason $n");
            } catch (StudioException $e) {
                $this->assertSame('bad_request', $e->codeName);
            }
        }
        $this->credits(5);
        $this->expectException(StudioException::class); // a negative adjustment cannot overdraw
        Credits::grant($this->agency->id, -6, 'adjustment', 'x');
    }
}

