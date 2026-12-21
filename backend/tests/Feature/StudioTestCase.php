<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use App\Modules\Studio\Credits;
use App\Modules\Studio\Models\StudioRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

abstract class StudioTestCase extends TestCase
{
    use RefreshDatabase;

    protected Agency $agency;

    protected User $owner;

    protected User $viewer;

    protected User $other; // admin of ANOTHER agency

    protected Agency $otherAgency;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->agency = Agency::create(['name' => 'A']);
        $this->otherAgency = Agency::create(['name' => 'B']);
        $this->owner = $this->member($this->agency, 'owner');
        $this->viewer = $this->member($this->agency, 'viewer');
        $this->other = $this->member($this->otherAgency, 'admin');
    }

    protected function member(Agency $a, string $role, ?array $permissions = null, ?string $clientId = null): User
    {
        $u = User::factory()->create();
        AgencyMember::create(['agency_id' => $a->id, 'user_id' => $u->id, 'role' => $role, 'permissions' => $permissions, 'client_id' => $clientId]);

        return $u;
    }

    protected function credits(int $n, ?Agency $a = null): void
    {
        Credits::grant(($a ?? $this->agency)->id, $n, 'purchase', 'test');
    }

    protected function mkBrand(?Agency $a = null, array $extra = []): StudioRow
    {
        return StudioRow::t('studio_brands')->create(['agency_id' => ($a ?? $this->agency)->id, 'name' => 'Brand', 'status' => 'ready', 'created_at' => now(), 'updated_at' => now()] + $extra);
    }

    protected function mkPost(?Agency $a = null, array $extra = []): StudioRow
    {
        $a ??= $this->agency;

        return \App\Modules\Studio\Posts::create(['agency_id' => $a->id, 'brand_id' => $this->mkBrand($a)->id, 'week_start' => '2026-12-21', 'format' => 'image', 'headline' => 'TEST-H'] + $extra, null);
    }

    protected function platformAdmin(): User
    {
        $u = User::factory()->create();
        DB::table('platform_admins')->insert(['user_id' => $u->id]);

        return $u;
    }

    protected function balance(?Agency $a = null): int
    {
        return Credits::balance(($a ?? $this->agency)->id);
    }
}

