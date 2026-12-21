<?php

namespace Tests\Feature;

use App\Models\Agency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CoreModulesTest extends TestCase
{
    use CoreWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    public function test_every_new_agency_gets_the_ads_module_and_the_catalog_is_seeded(): void
    {
        $this->assertDatabaseHas('agency_modules', ['agency_id' => $this->agency->id, 'module_id' => 'ads', 'status' => 'active']);
        $r = $this->as($this->viewer)->getJson('/api/modules')->assertOk();
        $this->assertSame(['ads', 'studio'], array_column($r->json('modules'), 'id'));
    }

    public function test_staff_read_their_agencys_modules_but_nobody_elses(): void
    {
        $this->as($this->viewer)->getJson("/api/agencies/{$this->agency->id}/modules")->assertOk()->assertJsonPath('0.module_id', 'ads');
        $this->as($this->clientUser)->getJson("/api/agencies/{$this->agency->id}/modules")->assertForbidden();
        $this->as($this->otherOwner)->getJson("/api/agencies/{$this->agency->id}/modules")->assertForbidden();
    }

    public function test_only_platform_admins_write_modules(): void
    {
        $a = $this->agency->id;
        foreach ([$this->owner, $this->otherOwner] as $u) {
            $this->as($u)->putJson("/api/admin/agencies/$a/modules/studio", ['status' => 'active'])->assertForbidden();
            $this->putJson('/api/admin/modules/x', ['name' => 'X'])->assertForbidden();
            $this->getJson('/api/admin/agencies')->assertForbidden();
            $this->deleteJson('/api/admin/modules/ads')->assertForbidden();
        }
        $this->assertSame(2, DB::table('modules')->count());

        DB::table('platform_admins')->insert(['user_id' => $this->viewer->id]);
        $this->as($this->viewer)->getJson('/api/me')->assertJsonPath('isPlatformAdmin', true);
        $this->getJson('/api/admin/agencies')->assertOk()->assertJsonCount(2);
        $this->putJson("/api/admin/agencies/$a/modules/studio", ['status' => 'trial'])->assertOk()->assertJsonPath('status', 'trial');
        $this->putJson("/api/admin/agencies/$a/modules/studio", ['status' => 'bogus'])->assertStatus(422);
        $this->putJson("/api/admin/agencies/$a/modules/nope", ['status' => 'active'])->assertNotFound();
        $this->putJson('/api/admin/modules/crm', ['name' => 'CRM', 'sort' => 3])->assertOk();
        $this->putJson('/api/admin/module-plans/crm-pro', ['module_id' => 'crm', 'name' => 'Pro', 'price_usd' => 19])->assertOk();
        $this->putJson("/api/admin/agencies/$a/modules/crm", ['status' => 'active', 'plan_id' => 'crm-pro'])->assertOk()->assertJsonPath('plan_id', 'crm-pro');
        $this->deleteJson('/api/admin/modules/crm')->assertNoContent();
        $this->assertDatabaseMissing('agency_modules', ['module_id' => 'crm']);
        // platform admins also read any agency's modules
        $this->as($this->viewer)->getJson('/api/agencies/'.Agency::where('name', 'Other')->value('id').'/modules')->assertOk();
    }
}
