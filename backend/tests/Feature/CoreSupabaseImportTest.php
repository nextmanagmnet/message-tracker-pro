<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CoreSupabaseImportTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        // GoTrue-style bcrypt hash ($2a$, cost 10)
        $hash = '$2a$'.substr(password_hash('their-old-pass', PASSWORD_BCRYPT, ['cost' => 10]), 4);
        $this->file = tempnam(sys_get_temp_dir(), 'sbx');
        file_put_contents($this->file, str_replace('__HASH__', $hash, file_get_contents(base_path('tests/fixtures/supabase-export.json'))));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_import_brings_users_agencies_and_team_over_and_old_passwords_still_work(): void
    {
        $this->artisan('supabase:import', ['file' => $this->file])->assertSuccessful();

        $this->assertDatabaseHas('users', ['email' => 'owner@example.com', 'name' => 'Olivia Owner', 'needs_password' => false]);
        $this->assertDatabaseHas('users', ['email' => 'invited@example.com', 'needs_password' => true, 'email_verified_at' => null]);
        $this->assertSame('{clients,funding}', '{'.implode(',', json_decode(DB::table('agency_members')->where('role', 'admin')->value('permissions'))).'}');
        $this->assertNull(DB::table('agency_members')->where('role', 'owner')->value('permissions'));
        $this->assertDatabaseHas('agencies', ['name' => 'Fixture Agency']);
        $this->assertDatabaseHas('profiles', ['email' => 'admin@example.com', 'avatar_url' => 'https://img.test/a.png']);
        $this->assertSame(1, DB::table('platform_admins')->count());
        $this->assertDatabaseHas('team_invites', ['email' => 'invited@example.com', 'role' => 'viewer']);
        $this->assertDatabaseHas('agency_modules', ['module_id' => 'studio', 'status' => 'trial']);
        $this->assertDatabaseHas('agency_modules', ['module_id' => 'ads']); // the default-module trigger ran

        $this->postJson('/api/login', ['email' => 'Owner@Example.com', 'password' => 'their-old-pass'])->assertOk()
            ->assertJsonPath('membership.role', 'owner')->assertJsonPath('agency.name', 'Fixture Agency')->assertJsonPath('isPlatformAdmin', true)
            ->assertJsonPath('clients.0.name', 'Fixture Client');
        $this->postJson('/api/login', ['email' => 'admin@example.com', 'password' => 'their-old-pass'])->assertOk()->assertJsonPath('membership.permissions', ['clients', 'funding']);
        $this->postJson('/api/login', ['email' => 'admin@example.com', 'password' => 'wrong'])->assertStatus(422);
        // an account that had no password cannot be signed into until the invite is accepted
        $this->postJson('/api/login', ['email' => 'invited@example.com', 'password' => ''])->assertStatus(422);
    }

    public function test_import_is_repeatable_and_does_not_duplicate(): void
    {
        $this->artisan('supabase:import', ['file' => $this->file])->assertSuccessful();
        $this->artisan('supabase:import', ['file' => $this->file])->assertSuccessful();
        $this->assertSame(3, User::count());
        $this->assertSame(2, DB::table('agency_members')->count());
        $this->assertSame(1, DB::table('agencies')->count());
    }

    public function test_import_is_all_or_nothing(): void
    {
        $data = json_decode(file_get_contents($this->file), true);
        $data['clients'][] = ['id' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', 'agency_id' => 'ffffffff-ffff-4fff-8fff-ffffffffffff', 'name' => 'Orphan'];
        file_put_contents($this->file, json_encode($data));
        try {
            $this->artisan('supabase:import', ['file' => $this->file]);
        } catch (\Throwable) {
        }
        $this->assertSame(0, User::count());
        $this->assertSame(0, DB::table('agencies')->count());
    }

    public function test_a_bad_file_is_refused(): void
    {
        $this->artisan('supabase:import', ['file' => '/no/such/file.json'])->assertFailed();
        file_put_contents($this->file, 'not json');
        $this->artisan('supabase:import', ['file' => $this->file])->assertFailed();
    }
}
