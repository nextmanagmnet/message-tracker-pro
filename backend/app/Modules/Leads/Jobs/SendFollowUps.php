<?php

namespace App\Modules\Leads\Jobs;

use App\Modules\Leads\Models\AiAgentSettings;
use App\Modules\Leads\Models\Conversation;
use App\Modules\Leads\Models\Message;
use App\Modules\Leads\Support\Funnel;
use App\Modules\Leads\Support\Llm;
use App\Modules\Leads\Support\Tone;
use App\Modules\Leads\Support\WhatsAppSender;
use Illuminate\Support\Facades\Cache;

// Scheduled every 15 minutes via fanOut() into FollowUpClient jobs (ai-followups): nudges AI-active chats that went quiet, within each client's allowed hours.
class SendFollowUps
{
    private const SCHEMA = ['type' => 'object', 'properties' => ['message' => ['type' => 'string']], 'required' => ['message'], 'additionalProperties' => false];

    private static function settings()
    {
        return AiAgentSettings::where('enabled', true)->where('follow_up_enabled', true);
    }

    /** Scheduler entry: one queued job per client with follow-ups on, instead of every client in one long run. */
    public static function fanOut(): int
    {
        if (! Llm::enabled()) {
            return 0;
        }
        $n = 0;
        self::settings()->select('client_id')->chunkById(200, function ($rows) use (&$n) {
            foreach ($rows as $row) {
                if (Cache::add("leads:followup:{$row->client_id}", 1, 600)) { // one in flight per client
                    FollowUpClient::dispatch($row->client_id);
                    $n++;
                }
            }
        }, 'client_id');

        return $n;
    }

    /**
     * @param  string[]|null  $clientIds  restrict to these clients (a queued job); null = all
     * @return int follow-ups sent
     */
    public function __invoke(WhatsAppSender $sender, ?array $clientIds = null): int
    {
        if (! Llm::enabled()) {
            return 0;
        }
        $now = now()->toDateTimeImmutable();
        $deadline = microtime(true) + 200;
        $sent = 0;
        $settings = self::settings()->when($clientIds !== null, fn ($q) => $q->whereIn('client_id', $clientIds))->get();
        foreach ($settings as $s) {
            $convs = Conversation::where('client_id', $s->client_id)->where('agent_status', 'ai_active')->where('follow_up_count', '<', $s->follow_up_max ?? 2)
                ->whereNotNull('last_outbound_at')->limit(100)->get();
            foreach ($convs as $c) {
                if (microtime(true) > $deadline) {
                    break 2; // the next tick picks the rest up
                }
                $iso = fn ($d) => $d?->toIso8601String();
                if (! Funnel::isFollowUpEligible([
                    'agentStatus' => $c->agent_status, 'followUpEnabled' => true, 'lastInboundAt' => $iso($c->last_inbound_at),
                    'lastOutboundAt' => $iso($c->last_outbound_at), 'lastFollowUpAt' => $iso($c->last_follow_up_at), 'followUpCount' => $c->follow_up_count ?? 0,
                    'followUpMax' => $s->follow_up_max ?? 2, 'delayHours' => $s->follow_up_delay_hours ?? 24, 'allowedStart' => $s->allowed_hours_start ?? 9,
                    'allowedEnd' => $s->allowed_hours_end ?? 21, 'timezone' => $s->timezone ?: 'Asia/Riyadh', 'now' => $now,
                ])) {
                    continue;
                }
                $msgs = Message::where('conversation_id', $c->id)->orderByDesc('created_at')->limit(20)->get()->reverse();
                $raw = Llm::json('reply', "You write one short, friendly WhatsApp follow-up from a business to a customer who went quiet.\n"
                    ."Use the customer's language. Refer to what they were interested in. No pressure, no invented offers.\n"
                    .'Business information: '.($s->business_knowledge ?: '(none)').'. Tone: '.($s->tone ?: 'friendly').'.'.Tone::section($s->tone_profile),
                    "Chat (oldest first):\n".Llm::transcript($msgs), self::SCHEMA, 'low', 1024);
                $message = trim((string) (json_decode((string) $raw, true)['message'] ?? ''));
                if ($message === '') {
                    continue;
                }
                if ($sender->text($c->id, $message)) {
                    $c->update(['follow_up_count' => ($c->follow_up_count ?? 0) + 1, 'last_follow_up_at' => now()]);
                    $sent++;
                }
            }
        }

        return $sent;
    }
}
