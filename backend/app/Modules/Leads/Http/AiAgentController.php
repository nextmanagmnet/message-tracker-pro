<?php

namespace App\Modules\Leads\Http;

use App\Modules\Core\Access;
use App\Modules\Leads\AiAgent;
use App\Modules\Leads\Support\Llm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// POST api/ai-agent (user calls only; the webhook-triggered live reply is the RunAiAgent queued job).
//   { clientId, action: 'learn-tone' }                       agency owner/admin only
//   { clientId, dryRun: true, messages: [{role, text}] }     playground: nothing is sent
class AiAgentController
{
    public function __invoke(Request $r, AiAgent $agent): JsonResponse
    {
        if (! Llm::enabled()) {
            return response()->json(['error' => 'AI is not configured (LLM_API_KEY missing)'], 503);
        }
        $client = Access::client($r->user(), $r->input('clientId'));

        if ($r->input('action') === 'learn-tone') {
            $u = $r->user();
            if (! $u->hasAgencyRole($client->agency_id, 'owner') && ! $u->hasAgencyRole($client->agency_id, 'admin')) {
                Access::fail('Only agency owners and admins can do this', 403);
            }
            [$status, $body] = $agent->learnTone($client);

            return response()->json($body, $status);
        }
        $messages = $r->input('messages');
        if (! is_array($messages) || ! $messages) {
            return response()->json(['error' => 'messages are required'], 400);
        }
        $verdict = $agent->playground($client->id, $messages);

        return $verdict ? response()->json($verdict) : response()->json(['error' => 'The AI could not answer, try again'], 502);
    }
}
