<?php

namespace Tests\Feature;

use App\Models\AgencyMember;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CoreInvitesTest extends TestCase
{
    use CoreWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildWorld();
    }

    private function team(array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/team-invite', $body);
    }

    private function invite(string $email = 'new@example.com', array $extra = []): array
    {
        $r = $this->as($this->owner)->team(['action' => 'create', 'agencyId' => $this->agency->id, 'email' => $email, 'role' => 'admin', 'permissions' => ['funding', 'clients']] + $extra)
            ->assertOk()->assertJsonStructure(['success', 'inviteId', 'link']);
        parse_str(parse_url($r->json('link'), PHP_URL_QUERY), $q);

        return ['id' => $r->json('inviteId'), 'link' => $r->json('link')] + $q;
    }

    public function test_owner_invites_and_the_invited_person_sets_a_password_and_joins_with_the_permissions(): void
    {
        $inv = $this->invite('New@Example.com');
        $this->assertStringStartsWith('https://app.test/accept-invite?token=', $inv['link']);
        $this->assertDatabaseHas('team_invites', ['email' => 'new@example.com', 'role' => 'admin', 'accepted_at' => null]);
        $this->assertDatabaseHas('users', ['email' => 'new@example.com', 'needs_password' => true]);
        // the half-made login cannot sign in
        $this->postJson('/api/login', ['email' => 'new@example.com', 'password' => 'anything-at-all'])->assertStatus(422);

        $this->postJson('/api/auth/accept-invite', ['email' => 'new@example.com', 'token' => 'bad', 'password' => 'chosen-pass-1'])->assertStatus(422);
        $this->postJson('/api/auth/accept-invite', ['email' => 'new@example.com', 'token' => $inv['token'], 'password' => 'short'])->assertStatus(422);
        $r = $this->postJson('/api/auth/accept-invite', ['email' => 'new@example.com', 'token' => $inv['token'], 'password' => 'chosen-pass-1'])->assertOk();
        $r->assertJsonPath('membership.role', 'admin')->assertJsonPath('membership.agency_id', $this->agency->id)
            ->assertJsonPath('membership.permissions', ['clients', 'funding'])->assertJsonPath('user.user_metadata.needs_password', false);
        $this->assertNotNull(DB::table('team_invites')->where('id', $inv['id'])->value('accepted_at'));
        $this->postJson('/api/auth/accept-invite', ['email' => 'new@example.com', 'token' => $inv['token'], 'password' => 'chosen-pass-2'])->assertStatus(422); // one use
        $this->postJson('/api/login', ['email' => 'new@example.com', 'password' => 'chosen-pass-1'])->assertOk();
    }

    public function test_link_uses_the_callers_origin_only_when_allowed(): void
    {
        $this->as($this->owner);
        $a = $this->withHeader('Origin', 'https://alt.test')->team(['action' => 'create', 'agencyId' => $this->agency->id, 'email' => 'a@example.com', 'role' => 'viewer'])->json('link');
        $b = $this->withHeader('Origin', 'https://evil.test')->team(['action' => 'create', 'agencyId' => $this->agency->id, 'email' => 'b@example.com', 'role' => 'viewer'])->json('link');
        $this->assertStringStartsWith('https://alt.test/', $a);
        $this->assertStringStartsWith('https://app.test/', $b);
    }

    public function test_only_the_owner_manages_the_team(): void
    {
        $body = ['action' => 'create', 'agencyId' => $this->agency->id, 'email' => 'new@example.com', 'role' => 'viewer'];
        foreach ([$this->admin, $this->adminAll, $this->viewer, $this->clientUser, $this->otherOwner] as $u) {
            $this->as($u)->team($body)->assertForbidden();
        }
        $this->assertDatabaseMissing('team_invites', ['email' => 'new@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);
        $this->as($this->adminAll)->team(['action' => 'create', 'agencyId' => $this->agency->id, 'email' => 'x@example.com', 'role' => 'viewer'])->assertJsonPath('error', 'Only the agency owner can manage the team');
    }

    public function test_validation(): void
    {
        $this->as($this->owner);
        $base = ['action' => 'create', 'agencyId' => $this->agency->id, 'email' => 'v@example.com'];
        $this->team(['action' => 'nope'])->assertStatus(400);
        $this->team(['action' => 'create'])->assertStatus(404);
        $this->team($base + ['role' => 'owner'])->assertStatus(400)->assertJsonPath('error', 'Choose a role');
        $this->team($base + ['role' => 'client'])->assertStatus(400);
        $this->team($base + ['role' => 'admin', 'permissions' => []])->assertStatus(400)->assertJsonPath('error', 'Choose at least one permission');
        $this->team($base + ['role' => 'admin', 'permissions' => ['god']])->assertStatus(400)->assertJsonPath('error', 'Unknown permission');
        $this->team(['email' => 'bad'] + $base + ['role' => 'viewer'])->assertStatus(400);
        $this->team(['action' => 'create', 'agencyId' => $this->agency->id, 'email' => 'not-an-email', 'role' => 'viewer'])->assertStatus(400)->assertJsonPath('error', 'Enter a valid email address');
        $this->assertSame(0, DB::table('team_invites')->count());
        // a viewer never carries permissions
        $this->team($base + ['role' => 'viewer', 'permissions' => ['funding']])->assertOk();
        $this->assertSame('[]', DB::table('team_invites')->where('email', 'v@example.com')->value('permissions'));
    }

    public function test_an_email_that_already_has_a_login_is_refused_and_a_second_invite_cannot_stack(): void
    {
        $this->as($this->owner);
        $body = ['action' => 'create', 'agencyId' => $this->agency->id, 'role' => 'viewer'];
        $this->team($body + ['email' => $this->viewer->email])->assertStatus(409);
        $this->team($body + ['email' => 'once@example.com'])->assertOk();
        $this->team($body + ['email' => 'ONCE@example.com'])->assertStatus(409);
        $this->assertSame(1, DB::table('team_invites')->where('email', 'once@example.com')->count());
    }

    public function test_revoke_drops_the_invite_and_its_unused_login_but_not_an_accepted_one(): void
    {
        $inv = $this->invite('gone@example.com');
        $this->as($this->adminAll)->team(['action' => 'revoke', 'inviteId' => $inv['id']])->assertForbidden();
        $this->as($this->otherOwner)->team(['action' => 'revoke', 'inviteId' => $inv['id']])->assertForbidden();
        $this->as($this->owner)->team(['action' => 'revoke', 'inviteId' => $inv['id']])->assertOk();
        $this->assertDatabaseMissing('team_invites', ['id' => $inv['id']]);
        $this->assertDatabaseMissing('users', ['email' => 'gone@example.com']);
        $this->team(['action' => 'revoke', 'inviteId' => $inv['id']])->assertStatus(404);

        $kept = $this->invite('kept@example.com');
        $this->postJson('/api/auth/accept-invite', ['email' => 'kept@example.com', 'token' => $kept['token'], 'password' => 'chosen-pass-1'])->assertOk();
        $this->as($this->owner)->team(['action' => 'revoke', 'inviteId' => $kept['id']])->assertStatus(409);
        $this->assertDatabaseHas('users', ['email' => 'kept@example.com']);
    }

    public function test_update_changes_role_and_permissions_with_guards(): void
    {
        $m = fn (User $u) => AgencyMember::where('user_id', $u->id)->first();
        $this->as($this->owner);
        $this->team(['action' => 'update', 'memberId' => $m($this->viewer)->id, 'role' => 'admin', 'permissions' => ['campaigns']])->assertOk();
        $this->assertSame(['campaigns'], $m($this->viewer)->permissions);
        $this->team(['action' => 'update', 'memberId' => $m($this->viewer)->id, 'role' => 'viewer', 'permissions' => ['campaigns']])->assertOk();
        $this->assertSame([], $m($this->viewer)->permissions);
        $this->team(['action' => 'update', 'memberId' => $m($this->viewer)->id, 'role' => 'admin', 'permissions' => []])->assertStatus(400);
        $this->team(['action' => 'update', 'memberId' => $m($this->owner)->id, 'role' => 'viewer'])->assertStatus(409); // own role
        $this->team(['action' => 'update', 'memberId' => $m($this->clientUser)->id, 'role' => 'viewer'])->assertStatus(409);
        $this->team(['action' => 'update', 'memberId' => $m($this->otherOwner)->id, 'role' => 'viewer'])->assertForbidden(); // another agency's member
        $this->as($this->admin)->team(['action' => 'update', 'memberId' => $m($this->viewer)->id, 'role' => 'viewer'])->assertForbidden();
    }

    public function test_client_invite_needs_the_clients_permission_and_ties_the_login_to_one_client(): void
    {
        $body = ['action' => 'create', 'clientId' => $this->client->id, 'email' => 'cl@example.com'];
        foreach ([$this->viewer, $this->clientUser, $this->otherOwner] as $u) {
            $this->as($u)->postJson('/api/client-invite', $body)->assertForbidden();
        }
        $noClients = $this->member($this->agency, 'admin', ['permissions' => ['funding']]);
        $this->as($noClients)->postJson('/api/client-invite', $body)->assertForbidden()->assertJsonPath('code', 'no_permission');
        $this->as($this->admin)->postJson('/api/client-invite', ['clientId' => $this->client->id, 'email' => 'bad'] + ['action' => 'create'])->assertStatus(400);
        $this->postJson('/api/client-invite', ['action' => 'create', 'clientId' => (string) \Illuminate\Support\Str::uuid(), 'email' => 'cl@example.com'])->assertStatus(404);
        $this->postJson('/api/client-invite', ['action' => 'zzz'])->assertStatus(400);

        $r = $this->postJson('/api/client-invite', $body)->assertOk();
        parse_str(parse_url($r->json('link'), PHP_URL_QUERY), $q);
        $this->postJson('/api/client-invite', $body)->assertStatus(409); // login exists now

        $me = $this->postJson('/api/auth/accept-invite', ['email' => 'cl@example.com', 'token' => $q['token'], 'password' => 'chosen-pass-1'])->assertOk();
        $me->assertJsonPath('membership.role', 'client')->assertJsonPath('membership.client_id', $this->client->id);
        $this->assertSame([$this->client->id], array_column($me->json('clients'), 'id'));
    }

    public function test_client_invite_revoke(): void
    {
        $r = $this->as($this->adminAll)->postJson('/api/client-invite', ['action' => 'create', 'clientId' => $this->client->id, 'email' => 'cl@example.com'])->assertOk();
        $this->as($this->otherOwner)->postJson('/api/client-invite', ['action' => 'revoke', 'inviteId' => $r->json('inviteId')])->assertForbidden();
        $this->as($this->adminAll)->postJson('/api/client-invite', ['action' => 'revoke', 'inviteId' => $r->json('inviteId')])->assertOk();
        $this->assertDatabaseMissing('client_invites', ['email' => 'cl@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'cl@example.com']);
    }

    public function test_a_signed_in_verified_user_can_claim_a_pending_invite(): void
    {
        $this->invite('later@example.com');
        $u = User::where('email', 'later@example.com')->first();
        $this->as($u)->postJson('/api/invites/accept')->assertOk()->assertJsonPath('accepted', null); // email not verified yet
        $u->forceFill(['email_verified_at' => now()])->save();
        $this->postJson('/api/invites/accept')->assertOk()->assertJsonPath('accepted', 'team')->assertJsonPath('membership.role', 'admin');
        $this->postJson('/api/invites/accept')->assertJsonPath('accepted', null);
    }

    public function test_database_rules_for_roles_and_permissions(): void
    {
        // client role <=> client_id; permissions limited to the known four
        $this->expectException(QueryException::class);
        AgencyMember::create(['agency_id' => $this->agency->id, 'user_id' => User::factory()->create()->id, 'role' => 'client']);
    }

    public function test_permission_rules(): void
    {
        $a = $this->agency->id;
        $this->assertTrue($this->owner->hasAgencyPermission($a, 'funding'));
        $this->assertTrue($this->adminAll->hasAgencyPermission($a, 'campaigns')); // null = all
        $this->assertTrue($this->admin->hasAgencyPermission($a, 'clients'));
        $this->assertFalse($this->admin->hasAgencyPermission($a, 'funding'));
        $this->assertFalse($this->viewer->hasAgencyPermission($a, 'clients'));
        $this->assertFalse($this->clientUser->hasAgencyPermission($a, 'clients'));
        $this->assertFalse($this->otherOwner->hasAgencyPermission($a, 'clients'));
        $this->assertTrue($this->viewer->inAgency($a));
        $this->assertFalse($this->clientUser->inAgency($a));
        $this->assertTrue($this->clientUser->canAccessClient($this->client));
        $this->assertFalse($this->clientUser->canAccessClient($this->otherClient));
        $this->assertTrue($this->viewer->canAccessClient($this->client));
        $this->assertFalse($this->viewer->canAccessClient($this->otherClient));
    }

    public function test_members_list_is_for_staff_only_and_hides_client_logins(): void
    {
        $this->as($this->viewer)->getJson("/api/agencies/{$this->agency->id}/members")->assertOk()->assertJsonCount(4)
            ->assertJsonFragment(['permissions' => ['clients']]);
        $this->as($this->clientUser)->getJson("/api/agencies/{$this->agency->id}/members")->assertForbidden();
        $this->as($this->otherOwner)->getJson("/api/agencies/{$this->agency->id}/members")->assertForbidden();
    }

    public function test_client_crud_follows_the_clients_permission(): void
    {
        $a = $this->agency->id;
        $this->as($this->viewer)->postJson("/api/agencies/$a/clients", ['name' => 'X'])->assertForbidden();
        $this->as($this->otherOwner)->postJson("/api/agencies/$a/clients", ['name' => 'X'])->assertForbidden();
        $this->as($this->admin)->postJson("/api/agencies/$a/clients", ['name' => 'New'])->assertCreated();
        $this->postJson("/api/agencies/$a/clients", ['name' => ''])->assertStatus(422);
        $this->patchJson("/api/clients/{$this->client->id}", ['name' => 'Renamed'])->assertOk();
        $this->as($this->clientUser)->patchJson("/api/clients/{$this->client->id}", ['name' => 'Mine now'])->assertForbidden();
        $this->as($this->otherOwner)->patchJson("/api/clients/{$this->client->id}", ['name' => 'Hijack'])->assertForbidden();
        $this->as($this->viewer)->deleteJson("/api/clients/{$this->client->id}")->assertForbidden();
        $this->as($this->adminAll)->deleteJson("/api/clients/{$this->client->id}")->assertNoContent();
        $this->assertDatabaseMissing('clients', ['id' => $this->client->id]);
    }

    public function test_pending_invites_member_removal_agency_rename_and_setup_status(): void
    {
        $a = $this->agency->id;
        $inv = $this->invite('pend@example.com');
        $this->as($this->owner)->getJson("/api/agencies/$a/team-invites")->assertOk()->assertJsonPath('0.email', 'pend@example.com')->assertJsonPath('0.permissions', ['clients', 'funding']);
        foreach ([$this->adminAll, $this->viewer, $this->otherOwner] as $u) {
            $this->as($u)->getJson("/api/agencies/$a/team-invites")->assertForbidden();
        }
        $this->as($this->owner)->postJson('/api/client-invite', ['action' => 'create', 'clientId' => $this->client->id, 'email' => 'cu@example.com'])->assertOk();
        $this->getJson("/api/clients/{$this->client->id}/invites")->assertOk()->assertJsonPath('invites.0.email', 'cu@example.com')->assertJsonPath('users.0.user_id', $this->clientUser->id);
        $this->as($this->viewer)->getJson("/api/clients/{$this->client->id}/invites")->assertForbidden();
        $this->as($this->otherOwner)->getJson("/api/clients/{$this->client->id}/invites")->assertForbidden();

        $mid = fn (User $u) => AgencyMember::where('user_id', $u->id)->value('id');
        $this->as($this->adminAll)->deleteJson("/api/agencies/$a/members/".$mid($this->viewer))->assertForbidden();
        $this->as($this->otherOwner)->deleteJson("/api/agencies/$a/members/".$mid($this->viewer))->assertForbidden();
        $this->as($this->owner)->deleteJson("/api/agencies/$a/members/".$mid($this->owner))->assertStatus(409);
        $this->deleteJson("/api/agencies/$a/members/".$mid($this->viewer))->assertNoContent();
        $this->deleteJson("/api/agencies/{$this->other->id}/members/".$mid($this->otherOwner))->assertForbidden();

        $this->as($this->viewer)->patchJson("/api/agencies/$a", ['name' => 'X'])->assertForbidden();
        $this->as($this->adminAll)->patchJson("/api/agencies/$a", ['name' => 'Renamed'])->assertOk();
        $this->assertDatabaseHas('agencies', ['id' => $a, 'name' => 'Renamed']);

        $this->as($this->clientUser)->getJson("/api/clients/{$this->client->id}/setup-status")->assertOk()->assertExactJson(['whatsapp' => false, 'tiktok' => false, 'meta' => false, 'ai' => false]);
        $this->getJson("/api/clients/{$this->otherClient->id}/setup-status")->assertForbidden();
    }
}
