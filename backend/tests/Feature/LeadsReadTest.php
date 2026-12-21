<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use App\Modules\Leads\Models\Conversation;
use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeadsReadTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Agency $agency;

    private function user(string $role, ?string $clientId = null): User
    {
        $u = User::factory()->create();
        AgencyMember::create(['agency_id' => $this->agency->id, 'user_id' => $u->id, 'role' => $role, 'client_id' => $clientId]);

        return $u;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->agency = Agency::create(['name' => 'A']);
        $this->client = Client::create(['agency_id' => $this->agency->id, 'name' => 'C']);
    }

    private function seedChat(?Client $c = null): array
    {
        $c ??= $this->client;
        $lead = Lead::create(['client_id' => $c->id, 'sender_phone_hash' => 'h', 'first_message' => 'first', 'stage' => 'new']);
        $conv = Conversation::create(['client_id' => $c->id, 'lead_id' => $lead->id, 'agent_status' => 'off', 'last_message_at' => now()]);
        Message::create(['conversation_id' => $conv->id, 'client_id' => $c->id, 'direction' => 'in', 'author' => 'lead', 'text' => 'latest']);

        return [$lead, $conv];
    }

    public function test_inbox_returns_chats_with_lead_and_preview_scoped_to_the_client(): void
    {
        [$lead] = $this->seedChat();
        $other = Client::create(['agency_id' => Agency::create(['name' => 'B'])->id, 'name' => 'O']);
        $this->seedChat($other);
        $q = '?from='.urlencode(now()->subDay()->toIso8601String()).'&to='.urlencode(now()->addDay()->toIso8601String());

        Sanctum::actingAs($this->user('viewer'));
        $r = $this->getJson("/api/clients/{$this->client->id}/inbox$q")->assertOk();
        $this->assertCount(1, $r->json('chats'));
        $this->assertSame($lead->id, $r->json('chats.0.lead.id'));
        $this->assertSame('latest', $r->json('chats.0.last_message_text'));
        $this->assertCount(1, $r->json('started'));
        $this->getJson("/api/clients/{$other->id}/inbox$q")->assertForbidden();
    }

    public function test_lead_detail_and_dates_filter(): void
    {
        [$lead, $conv] = $this->seedChat();
        Sanctum::actingAs($this->user('client', $this->client->id));
        $r = $this->getJson("/api/leads/{$lead->id}")->assertOk();
        $this->assertSame($conv->id, $r->json('conversation.id'));
        $this->assertSame('confirmation', $r->json('purchase_trigger'));
        $this->getJson("/api/clients/{$this->client->id}/leads?from=".urlencode(now()->addDay()->toIso8601String()))->assertOk()->assertJsonCount(0, 'leads');
    }

    public function test_only_owner_or_admin_edits_a_lead_and_only_whitelisted_fields(): void
    {
        [$lead] = $this->seedChat();
        Sanctum::actingAs($this->user('viewer'));
        $this->patchJson("/api/leads/{$lead->id}", ['stage' => 'client'])->assertForbidden();
        Sanctum::actingAs($this->user('client', $this->client->id));
        $this->patchJson("/api/leads/{$lead->id}", ['stage' => 'client'])->assertForbidden();
        Sanctum::actingAs($this->user('admin'));
        $this->patchJson("/api/leads/{$lead->id}", ['stage' => 'client', 'order_value' => 50, 'order_currency' => 'USD', 'client_id' => 'x'])->assertOk();
        $lead->refresh();
        $this->assertSame('client', $lead->stage);
        $this->assertSame($this->client->id, $lead->client_id);
        $this->patchJson("/api/leads/{$lead->id}", ['stage' => 'bogus'])->assertStatus(422);
        Sanctum::actingAs(User::factory()->create());
        $this->patchJson("/api/leads/{$lead->id}", ['stage' => 'new'])->assertForbidden();
    }
}
