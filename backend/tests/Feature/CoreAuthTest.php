<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CoreAuthTest extends TestCase
{
    use CoreWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    public function test_supabase_bcrypt_hash_logs_in_and_gets_upgraded(): void
    {
        // GoTrue writes $2a$10$...; PHP makes $2y$ with the same algorithm, so swap the prefix.
        $hash = '$2a$'.substr(password_hash('secret-pass', PASSWORD_BCRYPT, ['cost' => 10]), 4);
        $u = User::factory()->create(['email' => 'sb@example.com']);
        DB::table('users')->where('id', $u->id)->update(['password' => $hash]);

        $this->postJson('/api/login', ['email' => 'SB@example.com', 'password' => 'secret-pass'])
            ->assertOk()->assertJsonStructure(['token', 'user' => ['id', 'email'], 'profile', 'membership', 'agency', 'clients', 'modules', 'isPlatformAdmin']);
        $this->assertNotNull($u->fresh()->last_sign_in_at);
        $this->assertTrue(Hash::check('secret-pass', $u->fresh()->password));
        $this->postJson('/api/login', ['email' => 'sb@example.com', 'password' => 'secret-pass'])->assertOk();
    }

    public function test_bad_password_unknown_email_and_unconfirmed_email_are_refused(): void
    {
        $this->postJson('/api/login', ['email' => $this->owner->email, 'password' => 'nope'])->assertStatus(422)->assertJsonPath('error', 'Wrong email or password');
        $this->postJson('/api/login', ['email' => 'ghost@example.com', 'password' => 'password'])->assertStatus(422);
        $this->owner->forceFill(['email_verified_at' => null])->save();
        $this->postJson('/api/login', ['email' => $this->owner->email, 'password' => 'password'])->assertStatus(403)->assertJsonPath('error', 'Email not confirmed');
    }

    public function test_me_returns_memberships_roles_and_permissions(): void
    {
        $r = $this->as($this->admin)->getJson('/api/me')->assertOk();
        $r->assertJsonPath('membership.role', 'admin')->assertJsonPath('membership.permissions', ['clients'])
            ->assertJsonPath('agency.id', $this->agency->id)->assertJsonPath('isPlatformAdmin', false)
            ->assertJsonPath('modules.0.module_id', 'ads');
        $this->assertCount(1, $r->json('clients'));
        $this->as($this->adminAll)->getJson('/api/me')->assertJsonPath('membership.permissions', null);
    }

    public function test_me_needs_a_token_and_client_login_sees_only_its_client(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->as($this->clientUser);
        $r = $this->getJson('/api/me')->assertJsonPath('membership.role', 'client');
        $this->assertSame([$this->client->id], array_column($r->json('clients'), 'id'));
    }

    public function test_register_creates_an_agency_or_an_individual_workspace(): void
    {
        $this->postJson('/api/register', ['email' => 'New@Example.com', 'password' => 'longenough', 'full_name' => 'Nora', 'company_name' => 'Nora Co', 'account_type' => 'agency'])
            ->assertCreated()->assertJsonPath('membership.role', 'owner')->assertJsonPath('agency.name', 'Nora Co')->assertJsonPath('agency.account_type', 'agency')
            ->assertJsonPath('modules.0.module_id', 'ads');
        $this->assertSame(0, DB::table('clients')->where('name', 'Nora Co')->count());

        $r = $this->postJson('/api/register', ['email' => 'solo@example.com', 'password' => 'longenough', 'full_name' => 'Sam', 'account_type' => 'individual'])->assertCreated();
        $this->assertSame(['Sam'], array_column($r->json('clients'), 'name'));
        $this->assertSame('individual', $r->json('agency.account_type'));
        $this->assertDatabaseHas('profiles', ['email' => 'solo@example.com', 'full_name' => 'Sam']);
    }

    public function test_register_validates_and_refuses_a_taken_email(): void
    {
        $this->postJson('/api/register', ['email' => 'x@example.com', 'password' => 'short'])->assertStatus(422);
        $this->postJson('/api/register', ['email' => 'not-an-email', 'password' => 'longenough'])->assertStatus(422);
        $this->postJson('/api/register', ['email' => strtoupper($this->owner->email), 'password' => 'longenough'])->assertStatus(409);
    }

    public function test_individual_accounts_are_limited_to_one_client(): void
    {
        $r = $this->postJson('/api/register', ['email' => 'solo@example.com', 'password' => 'longenough', 'account_type' => 'individual'])->assertCreated();
        $agencyId = $r->json('agency.id');
        $this->withToken($r->json('token'))->postJson("/api/agencies/{$agencyId}/clients", ['name' => 'Second'])->assertStatus(409)->assertJsonPath('code', 'limit');
    }

    public function test_password_reset_flow(): void
    {
        Notification::fake();
        $this->postJson('/api/auth/forgot-password', ['email' => 'ghost@example.com'])->assertOk(); // no leak
        Notification::assertNothingSent();
        $this->postJson('/api/auth/forgot-password', ['email' => $this->viewer->email])->assertOk();
        $token = null;
        Notification::assertSentTo($this->viewer, ResetPassword::class, function ($n) use (&$token) {
            $token = $n->token;

            return true;
        });

        $this->postJson('/api/auth/reset-password', ['email' => $this->viewer->email, 'token' => 'wrong', 'password' => 'brand-new-pass'])->assertStatus(422);
        $this->postJson('/api/auth/reset-password', ['email' => $this->viewer->email, 'token' => $token, 'password' => 'brand-new-pass'])->assertOk();
        $this->postJson('/api/auth/reset-password', ['email' => $this->viewer->email, 'token' => $token, 'password' => 'again-again-1'])->assertStatus(422); // one use
        $this->postJson('/api/login', ['email' => $this->viewer->email, 'password' => 'brand-new-pass'])->assertOk();
        $this->postJson('/api/login', ['email' => $this->viewer->email, 'password' => 'password'])->assertStatus(422);
    }

    public function test_reset_mail_links_to_the_app(): void
    {
        Notification::fake();
        $this->postJson('/api/auth/forgot-password', ['email' => $this->viewer->email])->assertOk();
        Notification::assertSentTo($this->viewer, ResetPassword::class, function ($n) {
            $url = ResetPassword::$createUrlCallback ? call_user_func(ResetPassword::$createUrlCallback, $this->viewer, $n->token) : '';

            return str_starts_with($url, 'https://app.test/reset-password?token=');
        });
    }

    public function test_change_password_needs_the_current_one(): void
    {
        $this->as($this->viewer);
        $this->postJson('/api/auth/password', ['password' => 'brand-new-pass'])->assertStatus(422);
        $this->postJson('/api/auth/password', ['password' => 'brand-new-pass', 'current_password' => 'wrong'])->assertStatus(422);
        $this->postJson('/api/auth/password', ['password' => 'short', 'current_password' => 'password'])->assertStatus(422);
        $this->assertTrue(Hash::check('password', $this->viewer->fresh()->password));
    }

    public function test_change_password_succeeds_and_signs_out_other_sessions(): void
    {
        $login = fn () => $this->postJson('/api/login', ['email' => $this->viewer->email, 'password' => 'password'])->json('token');
        $other = $login();
        $mine = $login();
        $this->withToken($mine)->postJson('/api/auth/password', ['password' => 'brand-new-pass', 'current_password' => 'password'])->assertOk();
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->postJson('/api/login', ['email' => $this->viewer->email, 'password' => 'brand-new-pass'])->assertOk();
        $this->assertNotSame($other, $mine);
    }

    public function test_logout_revokes_the_token(): void
    {
        $token = $this->postJson('/api/login', ['email' => $this->viewer->email, 'password' => 'password'])->json('token');
        $this->withToken($token)->postJson('/api/logout')->assertNoContent();
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }
}
