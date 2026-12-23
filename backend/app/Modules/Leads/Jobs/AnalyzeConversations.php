<?php

namespace App\Modules\Leads\Jobs;

use App\Modules\Ads\Support\Conversions;
use App\Modules\Ads\Support\Funnel as AdsFunnel;
use App\Modules\Leads\Models\Conversation;
use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Models\Message;
use App\Modules\Leads\Support\Funnel;
use App\Modules\Leads\Support\Llm;
use Illuminate\Support\Facades\Cache;

// Scheduled every 5 minutes via fanOut() into AnalyzeBatch jobs (analyze-conversation): classifies quiet chats as real / qualified / client and reports the stage.
class AnalyzeConversations
{
    private const SYSTEM = <<<'TXT'
You review WhatsApp chats between a business and a person who messaged it from an ad.
Decide how far the person got in the buying journey. Chats may be in Arabic, English, or a mix.

Stages:
- "real": a genuine person interested in the business, but no clear buying intent yet.
- "qualified": clear buying intent, e.g. asks price, size, availability, delivery, booking, or how to order.
- "client": an order or booking is confirmed in the chat, e.g. the business confirms the order, the customer sends an address or payment confirmation, or an appointment is booked.

Set is_spam=true for bots, wrong numbers, job seekers, competitors, scams, or chats with no real interest.
order_value: the order total if stated (number only), else null. currency: ISO code if known (e.g. SAR, AED, USD), else null.
confidence: 0..1, how sure you are about the stage. evidence: a short quote or reason. language: the customer's language code.
TXT;

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'is_spam' => ['type' => 'boolean'], 'stage' => ['type' => 'string', 'enum' => ['real', 'qualified', 'client']],
            'order_value' => ['type' => ['number', 'null']], 'currency' => ['type' => ['string', 'null']], 'confidence' => ['type' => 'number'],
            'evidence' => ['type' => 'string'], 'language' => ['type' => 'string'],
        ],
        'required' => ['is_spam', 'stage', 'order_value', 'currency', 'confidence', 'evidence', 'language'],
        'additionalProperties' => false,
    ];

    public const BATCH = 10; // chats per queued job (a model call is a few seconds; the worker timeout is 300s)

    public const PER_RUN = 500; // chats queued per scheduler tick; the rest wait for the next one

    /** Scheduler entry: queue the due chats as small batches instead of analysing them in one long run. */
    public static function fanOut(): int
    {
        if (! Llm::enabled()) {
            return 0;
        }
        $ids = self::dueQuery()->limit(self::PER_RUN)->pluck('id')
            ->filter(fn ($id) => Cache::add("leads:analyze:$id", 1, 600)) // already queued by an earlier tick: skip
            ->values();
        foreach ($ids->chunk(self::BATCH) as $chunk) {
            AnalyzeBatch::dispatch($chunk->all());
        }

        return $ids->count();
    }

    // Debounce: only chats quiet for 3 minutes that changed since the last analysis.
    private static function dueQuery()
    {
        return Conversation::where('last_message_at', '<', now()->subMinutes(3))
            ->whereRaw('(analyzed_at IS NULL OR analyzed_at < last_message_at)')->orderBy('last_message_at');
    }

    /**
     * @param  string[]|null  $ids  restrict to these chats (a queued batch); null = the next 50 due chats
     * @return array{candidates:int,analyzed:int,reported:int}|null null when no model is configured
     */
    public function __invoke(?array $ids = null): ?array
    {
        if (! Llm::enabled()) {
            return null;
        }
        $deadline = microtime(true) + 200;
        $due = ($ids === null ? self::dueQuery()->limit(50) : self::dueQuery()->whereIn('id', $ids))->get(); // re-checks "still due": reruns are no-ops
        $analyzed = $reported = 0;
        foreach ($due as $conv) {
            if (microtime(true) > $deadline) {
                break;
            }
            $lead = Lead::find($conv->lead_id);
            if (! $lead || in_array($lead->stage, ['not_lead', 'client'], true)) {
                $conv->update(['analyzed_at' => now()]);

                continue;
            }
            $msgs = Message::where('conversation_id', $conv->id)->orderByDesc('created_at')->limit(30)->get()->reverse();
            $a = Funnel::parseAnalysis(Llm::json('classifier', self::SYSTEM, "Chat (oldest first):\n".Llm::transcript($msgs), self::SCHEMA, 'low', 1024));
            if (! $a) {
                continue; // retry next run
            }
            $analyzed++;
            $min = Funnel::AUTO_REPORT_CONFIDENCE;
            if ($a['is_spam']) {
                // Never auto-discard someone already showing buying intent; the user can still do it by hand.
                if ($a['confidence'] >= $min['not_lead'] && $lead->stage !== 'qualified' && Conversions::reportStage($lead->id, 'not_lead')['changed']) {
                    $reported++;
                }
            } elseif (AdsFunnel::canAdvance($lead->stage, $a['stage'])) {
                if ($a['confidence'] >= $min[$a['stage']]) {
                    $reported += (int) Conversions::reportStage($lead->id, $a['stage'], ['value' => $a['order_value'], 'currency' => $a['currency']])['changed'];
                } else {
                    $lead->update(['stage_suggestion' => $a['stage'], 'stage_confidence' => $a['confidence'], 'stage_evidence' => $a['evidence'],
                        ...($a['stage'] === 'client' ? ['order_value' => $a['order_value'], 'order_currency' => $a['currency']] : [])]);
                }
            }
            $conv->update(['analyzed_at' => now()]);
        }

        return ['candidates' => $due->count(), 'analyzed' => $analyzed, 'reported' => $reported];
    }
}
