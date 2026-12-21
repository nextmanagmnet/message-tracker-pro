<?php

namespace App\Modules\Leads\Http;

use App\Models\Client;
use App\Modules\Ads\Support\Conversions;
use App\Modules\Core\Access;
use App\Modules\Leads\Models\Conversation;
use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Support\WhatsAppSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// POST api/lead-actions: user actions on a lead from the Leads page. Body: { action, leadId, value?, currency?, text? }.
class LeadActionsController
{
    public function __invoke(Request $r, WhatsAppSender $sender): JsonResponse
    {
        $leadId = $r->input('leadId');
        if (! is_string($leadId) || $leadId === '') {
            return response()->json(['error' => 'leadId is required'], 400);
        }
        $lead = preg_match('/^[0-9a-f-]{36}$/i', $leadId) ? Lead::find($leadId) : null;
        if (! $lead) {
            return response()->json(['error' => 'Lead not found'], 404);
        }
        $client = Access::client($r->user(), $lead->client_id);
        $action = $r->input('action');

        return match ($action) {
            'mark_client' => $this->markClient($r, $lead),
            'mark_delivered', 'mark_returned' => $this->order($r, $lead, $client, $action === 'mark_delivered'),
            'mark_not_lead' => $this->stage($lead, 'not_lead'),
            'accept_suggestion' => $lead->stage_suggestion
                ? $this->stage($lead, $lead->stage_suggestion)
                : response()->json(['error' => 'No suggestion to accept'], 400),
            'send_message' => $this->send($r, $sender, $lead),
            'take_over' => $this->setAgent($lead, 'handed_off'),
            'hand_back' => $this->setAgent($lead, 'ai_active'),
            default => response()->json(['error' => 'Unknown action'], 400),
        };
    }

    // The order value/currency typed in the drawer; null (invalid) for a negative or non-numeric value.
    private function orderInput(Request $r): ?array
    {
        $v = $r->input('value');
        $value = $v === null || $v === '' ? null : (is_numeric($v) ? (float) $v : false);
        if ($value === false || ($value !== null && $value < 0)) {
            return null;
        }
        $c = $r->input('currency');

        return ['value' => $value, 'currency' => is_string($c) && $c !== '' ? strtoupper(substr($c, 0, 3)) : null];
    }

    private function markClient(Request $r, Lead $lead): JsonResponse
    {
        if (! ($order = $this->orderInput($r))) {
            return response()->json(['error' => 'Invalid order value'], 400);
        }
        if (! Conversions::reportStage($lead->id, 'client', $order)['changed']) {
            return response()->json(['error' => 'Lead is already a client or was marked not a lead'], 409);
        }

        return response()->json(['success' => true, 'stage' => 'client']);
    }

    // Delivery sends Purchase, so only agency owners/admins may do it.
    private function order(Request $r, Lead $lead, Client $client, bool $delivered): JsonResponse
    {
        Access::agencyPermission($r->user(), $client->agency_id, 'clients');
        if (! ($order = $this->orderInput($r))) {
            return response()->json(['error' => 'Invalid order value'], 400);
        }
        if (! Conversions::reportOrder($lead->id, $delivered ? 'deliver' : 'return', $order)['changed']) {
            return response()->json(['error' => "Nothing to change: the order is already in that state, or the lead isn't a client"], 409);
        }

        return response()->json(['success' => true, 'orderStatus' => $delivered ? 'delivered' : 'returned']);
    }

    private function stage(Lead $lead, string $stage): JsonResponse
    {
        $changed = Conversions::reportStage($lead->id, $stage)['changed'];

        return response()->json(['success' => $changed, 'stage' => $changed ? $stage : $lead->stage]);
    }

    private function send(Request $r, WhatsAppSender $sender, Lead $lead): JsonResponse
    {
        $text = is_string($r->input('text')) ? mb_substr(trim($r->input('text')), 0, 4000) : '';
        if ($text === '') {
            return response()->json(['error' => 'Message is empty'], 400);
        }
        if (! ($conv = Conversation::where('lead_id', $lead->id)->first())) {
            return response()->json(['error' => 'No conversation yet'], 404);
        }
        // Replying yourself pauses the AI on this chat.
        Conversation::whereKey($conv->id)->where('agent_status', 'ai_active')->update(['agent_status' => 'handed_off']);

        return $sender->text($conv->id, $text, false, 'owner')
            ? response()->json(['success' => true])
            : response()->json(['error' => "Couldn't send. Check that WhatsApp is connected."], 502);
    }

    private function setAgent(Lead $lead, string $status): JsonResponse
    {
        Conversation::where('lead_id', $lead->id)->update(['agent_status' => $status]);

        return response()->json(['success' => true, 'agentStatus' => $status]);
    }
}
