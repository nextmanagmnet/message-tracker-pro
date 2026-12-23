<?php

namespace App\Modules\Leads\Http;

use App\Models\Client;
use App\Modules\Leads\Models\AiAgentSettings;
use App\Modules\Leads\Models\Conversation;
use App\Modules\Leads\Models\ConversionEvent;
use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Models\Message;
use App\Modules\Leads\Models\WhatsappNumber;
use App\Modules\Leads\Support\Tone;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

// What the Supabase RLS policies let the browser read directly (leads, chats, lines, AI settings), now explicit and scoped to one client.
class ReadController
{
    public function leads(Request $r, Client $client): JsonResponse
    {
        Gate::authorize('access-client', $client);
        [$limit, $offset] = $this->page($r, 500, 1000);
        $q = Lead::where('client_id', $client->id)->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)->offset($offset);
        if (is_string($r->query('stage'))) {
            $q->where('stage', $r->query('stage'));
        }
        if (is_string($r->query('from'))) {
            $q->where('created_at', '>=', $r->query('from'));
        }
        if (is_string($r->query('to'))) {
            $q->where('created_at', '<=', $r->query('to'));
        }

        $rows = $q->get();

        return response()->json(['leads' => $rows->take($limit)->values(), 'has_more' => $rows->count() > $limit]);
    }

    /** Pagination for every list: ?limit (capped) and ?page (1-based). Fetches one extra row to tell the client whether more follow. */
    private function page(Request $r, int $default, int $max): array
    {
        $limit = max(1, min((int) $r->query('limit', $default), $max));

        return [$limit, ($limit * (max(1, (int) $r->query('page', 1)) - 1))];
    }

    public function conversations(Request $r, Client $client): JsonResponse
    {
        Gate::authorize('access-client', $client);
        [$limit, $offset] = $this->page($r, 100, 300);
        $rows = Conversation::where('client_id', $client->id)->orderByDesc('last_message_at')->orderByDesc('id')->limit($limit + 1)->offset($offset)->get();

        return response()->json(['conversations' => $rows->take($limit)->values(), 'has_more' => $rows->count() > $limit]);
    }

    public function messages(Request $r, Client $client, Conversation $conversation): JsonResponse
    {
        Gate::authorize('access-client', $client);
        abort_unless($conversation->client_id === $client->id, 404);
        [$limit, $offset] = $this->page($r, 500, 500);
        $rows = Message::where('conversation_id', $conversation->id)->orderBy('created_at')->orderBy('id')->limit($limit + 1)->offset($offset)->get();

        return response()->json(['messages' => $rows->take($limit)->values(), 'has_more' => $rows->count() > $limit]);
    }

    public function numbers(Client $client): JsonResponse
    {
        Gate::authorize('access-client', $client);

        return response()->json(['numbers' => WhatsappNumber::where('client_id', $client->id)->orderBy('created_at')->get()]);
    }

    public function settings(Request $r, Client $client): JsonResponse
    {
        Gate::authorize('access-client', $client);

        return response()->json(['settings' => AiAgentSettings::find($client->id)]);
    }

    // Owners and admins edit the AI settings (the RLS insert/update policies).
    public function saveSettings(Request $r, Client $client): JsonResponse
    {
        Gate::authorize('access-client', $client);
        $u = $r->user();
        abort_unless($u->hasAgencyRole($client->agency_id, 'owner') || $u->hasAgencyRole($client->agency_id, 'admin'), 403);
        $data = $r->validate([
            'enabled' => 'sometimes|boolean', 'business_knowledge' => 'sometimes|nullable|string|max:20000', 'tone' => 'sometimes|nullable|string|max:1000',
            'qualifying_questions' => 'sometimes|nullable|string|max:5000', 'handoff_rules' => 'sometimes|nullable|string|max:5000',
            'follow_up_enabled' => 'sometimes|boolean', 'follow_up_delay_hours' => 'sometimes|integer|min:1|max:720', 'follow_up_max' => 'sometimes|integer|between:0,5',
            'allowed_hours_start' => 'sometimes|integer|between:0,23', 'allowed_hours_end' => 'sometimes|integer|between:1,24',
            'timezone' => ['sometimes', 'string', fn ($a, $v, $fail) => in_array($v, DateTimeZone::listIdentifiers(), true) || $fail('Unknown timezone')],
            'tone_profile' => 'sometimes|nullable|string',
        ]);
        if (isset($data['tone_profile'])) {
            $data['tone_profile'] = Tone::clamp($data['tone_profile']);
        }
        $s = AiAgentSettings::updateOrCreate(['client_id' => $client->id], $data + ['updated_at' => now()]);

        return response()->json(['settings' => $s->fresh()]);
    }

    // Inbox: chats active in [from,to] with their lead and last message, plus the chats started in the range (reply-time stats).
    public function inbox(Request $r, Client $client): JsonResponse
    {
        Gate::authorize('access-client', $client);
        $r->validate(['from' => 'required|date', 'to' => 'required|date']);
        [$limit, $offset] = $this->page($r, 500, 500);
        $rows = Conversation::where('client_id', $client->id)->whereBetween('last_message_at', [$r->query('from'), $r->query('to')])
            ->orderByDesc('last_message_at')->orderByDesc('id')->limit($limit + 1)->offset($offset)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $leads = Lead::whereIn('id', $rows->pluck('lead_id'))->get()->keyBy('id');
        $last = Message::whereIn('conversation_id', $rows->pluck('id'))->orderByDesc('created_at')->get(['conversation_id', 'text'])->unique('conversation_id')->pluck('text', 'conversation_id');
        $chats = $rows->filter(fn ($c) => $leads->has($c->lead_id))->map(fn ($c) => $c->toArray() + ['lead' => $leads[$c->lead_id], 'last_message_text' => $last[$c->id] ?? null])->values();
        $started = Conversation::where('client_id', $client->id)->whereBetween('created_at', [$r->query('from'), $r->query('to')])->limit(2000)
            ->get(['assigned_to', 'created_at', 'first_reply_at', 'last_inbound_at', 'last_outbound_at', 'last_message_at']);

        return response()->json(['chats' => $chats, 'started' => $started, 'has_more' => $more]);
    }

    // Everything the lead drawer shows in one read.
    public function lead(Request $r, Lead $lead): JsonResponse
    {
        $client = Client::findOrFail($lead->client_id);
        Gate::authorize('access-client', $client);
        $conv = Conversation::where('lead_id', $lead->id)->first(['id', 'agent_status']);

        return response()->json([
            'lead' => $lead,
            'conversation' => $conv,
            'events' => ConversionEvent::where('lead_id', $lead->id)->orderByDesc('created_at')->get(['id', 'platform', 'event_name', 'stage', 'value', 'currency', 'status', 'sent_at', 'created_at']),
            'purchase_trigger' => $client->purchase_trigger,
        ]);
    }

    // Owners and admins correct a lead by hand (the RLS update policy). Whitelisted columns only.
    public function updateLead(Request $r, Lead $lead): JsonResponse
    {
        $client = Client::findOrFail($lead->client_id);
        Gate::authorize('access-client', $client);
        $u = $r->user();
        abort_unless($u->isPlatformAdmin() || $u->hasAgencyRole($client->agency_id, 'owner') || $u->hasAgencyRole($client->agency_id, 'admin'), 403);
        $data = $r->validate([
            'status' => 'sometimes|in:verified,pending,trash', 'stage' => 'sometimes|in:new,real,qualified,client,not_lead',
            'is_real' => 'sometimes|boolean', 'campaign_id' => 'sometimes|nullable|string|max:200', 'ad_id' => 'sometimes|nullable|string|max:200',
            'ad_platform' => 'sometimes|nullable|in:tiktok,meta', 'order_value' => 'sometimes|nullable|numeric|min:0', 'order_currency' => 'sometimes|nullable|string|size:3',
        ]);
        $lead->update($data);

        return response()->json(['lead' => $lead->fresh()]);
    }
}
