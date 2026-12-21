<?php

namespace App\Modules\Leads\Webhook;

use App\Models\Client;
use App\Modules\Ads\Support\Conversions;
use App\Modules\Ads\Support\Orders;
use App\Modules\Leads\Jobs\RunAiAgent;
use App\Modules\Leads\Models\AiAgentSettings;
use App\Modules\Leads\Models\Conversation;
use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Models\Message;
use App\Modules\Leads\Models\WhatsappNumber;
use App\Modules\Leads\Support\Funnel;
use App\Modules\Leads\Support\Scoring;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

// Stores one WhatsApp message (either direction) on the sender's lead/conversation (port of whatsapp-webhook/messages.ts + leads.ts).
class MessageHandler
{
    public static function phoneHash(string $jid): string
    {
        return hash('sha256', preg_replace('/\D/', '', explode('@', $jid)[0]));
    }

    public function handle(WhatsappNumber $num, array $m): void
    {
        $clientId = $num->client_id;
        $hash = self::phoneHash($m['jid']);
        $now = $m['ts'];
        $existing = Lead::where('client_id', $clientId)->where('sender_phone_hash', $hash)->orderBy('created_at')->first();

        if ($m['fromMe']) {
            $this->outgoing($clientId, $existing, $m, $now);

            return;
        }

        // ---- Incoming from the customer
        $newRealLead = false;
        if (! $existing) {
            if (! ($created = $this->createLead($num, $m, $hash))) {
                return;
            }
            $existing = $created['lead'];
            $newRealLead = $created['isReal'];
        }
        $ai = (bool) AiAgentSettings::whereKey($clientId)->value('enabled');
        $conv = Conversation::where('lead_id', $existing->id)->first();
        if (! $conv) {
            $id = (string) Str::uuid();
            // Concurrent delivery may have created it first: insert-or-ignore, then read.
            $made = DB::table('conversations')->insertOrIgnore(['id' => $id, 'client_id' => $clientId, 'whatsapp_number_id' => $num->id,
                'lead_id' => $existing->id, 'agent_status' => $ai ? 'ai_active' : 'off', 'follow_up_count' => 0, 'created_at' => now()]);
            $conv = Conversation::where('lead_id', $existing->id)->first();
            if ($made) {
                DB::table('conversation_contacts')->insert(['conversation_id' => $id, 'contact_jid' => $m['jid']]);
            }
        }
        if (! $conv) {
            return;
        }
        if (! Message::insertOnce(['conversation_id' => $conv->id, 'client_id' => $clientId, 'direction' => 'in', 'author' => 'lead', 'text' => $m['text'], 'external_id' => $m['externalId']])) {
            return; // duplicate delivery
        }

        $patch = ['last_inbound_at' => $now, 'last_message_at' => $now, 'follow_up_count' => 0];
        $status = $conv->agent_status;
        if (Funnel::isOptOut($m['text'])) {
            $status = $patch['agent_status'] = 'opted_out';
        } elseif ($ai && $status === 'off') {
            $status = $patch['agent_status'] = 'ai_active';
        }
        $conv->update($patch);

        if ($newRealLead) {
            Conversions::reportStage($existing->id, 'real');
        }
        if ($ai && $status === 'ai_active') {
            RunAiAgent::dispatch($conv->id, $now->getTimestampMs())->delay(now()->addSeconds(8)); // lets a burst of messages settle
        }
    }

    // The business typed on its phone (or the echo of an AI send).
    private function outgoing(string $clientId, ?Lead $lead, array $m, $now): void
    {
        $conv = $lead ? Conversation::where('lead_id', $lead->id)->first() : null;
        if (! $conv) {
            return; // business started the chat: not an ad lead
        }
        if ($m['externalId']) {
            if (Message::where('external_id', $m['externalId'])->exists()) {
                return;
            }
            $pending = Message::where('conversation_id', $conv->id)->where('author', 'ai')->where('text', $m['text'])
                ->where('external_id', 'like', 'pending:%')->first();
            if ($pending) {
                $pending->update(['external_id' => $m['externalId']]);

                return;
            }
        }
        if (! Message::insertOnce(['conversation_id' => $conv->id, 'client_id' => $clientId, 'direction' => 'out', 'author' => 'owner', 'text' => $m['text'], 'external_id' => $m['externalId']])) {
            return;
        }
        $patch = ['last_outbound_at' => $now, 'last_message_at' => $now];
        if ($conv->agent_status === 'ai_active') {
            $patch['agent_status'] = 'handed_off'; // owner took over
        }
        $conv->update($patch);

        // The business's order-confirmation message counts as a sale; delivery/return messages update the order.
        $client = Client::find($clientId);
        $event = Orders::eventFor($m['text'], [
            'order' => $client->order_marker ?? null,
            // The delivery phrase only counts in delivery mode, so confirmation-mode clients behave as before.
            'delivery' => ($client->purchase_trigger ?? null) === 'delivery' ? ($client->delivery_marker ?? null) : null,
            'return' => $client->return_marker ?? null,
        ]);
        if ($event === 'confirm') {
            Conversions::reportStage($lead->id, 'client', Orders::parseOrder($m['text']));
        } elseif ($event) {
            Conversions::reportOrder($lead->id, $event, Orders::parseOrder($m['text']));
        }
    }

    /** First message from a new sender: score it, attribute it to an ad/campaign, insert the lead. */
    private function createLead(WhatsappNumber $num, array $m, string $hash): ?array
    {
        $clientId = $num->client_id;
        $ref = Funnel::decodeRef($m['text']);
        // Clicks through the /go bridge carry a hidden ad_clicks id (table owned by the Ads module); older links put ttclid=/cid= in the text.
        $click = $ref !== null && Schema::hasTable('ad_clicks') ? DB::table('ad_clicks')->where('id', $ref)->first() : null;
        $textClid = $click->ttclid ?? Funnel::clidFromText($m['text']);
        $fbclid = Funnel::fbclid($m['text']);
        $referral = $m['referral'];
        $isMeta = (bool) $referral;
        $ctwa = $referral['ctwaClid'] ?? null;
        $attribution = $ctwa ? 'referral' : ($referral ? 'referral_partial' : ($textClid || $fbclid ? 'message_text' : 'none'));

        $senderLeads = Lead::where('sender_phone_hash', $hash)->limit(50)->get(['source_id']);
        $clickSecs = ! empty($referral['clickTs']) ? max(0, (int) round($m['ts']->getTimestamp() - $referral['clickTs'])) : null;
        $scored = Scoring::scoreLead([
            'message' => $m['text'], 'hasReferral' => $isMeta, 'ctwaClid' => $ctwa ?? $textClid ?? $fbclid, 'clickToMessageSeconds' => $clickSecs,
            'clientVelocity10m' => Lead::where('client_id', $clientId)->where('created_at', '>=', now()->subMinutes(10))->count(),
            'senderLeadCount' => $senderLeads->count(),
            'senderDistinctSources' => $senderLeads->pluck('source_id')->filter()->unique()->count(),
            'duplicateMessageText' => Lead::where('client_id', $clientId)->where('first_message', $m['text'])->exists(),
        ]);

        $campaignId = $isMeta && ($referral['adId'] ?? null)
            ? $this->metaCampaign($clientId, $referral['adId'])
            : ($click->campaign_id ?? Funnel::campaignCode($m['text']));
        // No click id, but a cid= matching one of this client's TikTok campaigns still ties the chat to that campaign.
        $knownTikTok = ! $isMeta && ! $textClid && ! $fbclid && $campaignId && Schema::hasTable('tiktok_campaigns')
            && DB::table('tiktok_campaigns')->where('client_id', $clientId)->where('campaign_id', $campaignId)->exists();
        $platform = $isMeta ? 'meta' : ($textClid || $knownTikTok ? 'tiktok' : ($fbclid ? 'meta' : null));

        $lead = Lead::create([
            'client_id' => $clientId, 'tenant_id' => $num->tenant_id, 'whatsapp_number_id' => $num->id, 'sender_phone_hash' => $hash,
            'ttclid' => $textClid, 'fbclid' => $fbclid, 'ctwa_clid' => $ctwa, 'source_id' => $referral['adId'] ?? null,
            'source_type' => $referral['sourceType'] ?? null, 'referral_headline' => $referral['headline'] ?? null,
            'attribution_source' => $attribution, 'ad_platform' => $platform, 'campaign_id' => $campaignId, 'ad_id' => $referral['adId'] ?? null,
            'first_message' => $m['text'], 'status' => $scored['status'], 'is_real' => $scored['isReal'], 'quality_score' => $scored['score'],
            'quality_signals' => $scored['signals'], 'is_repeat_lead' => $senderLeads->isNotEmpty(),
            'message_received_at' => $m['ts'], 'click_to_message_seconds' => $clickSecs, 'created_at' => now(),
        ]);

        return ['lead' => $lead, 'isReal' => $scored['isReal']];
    }

    // Optional read-only token; without it the lead still counts, just without a campaign id.
    private function metaCampaign(string $clientId, string $adId): ?string
    {
        if (! Schema::hasTable('meta_accounts')) {
            return null;
        }
        $token = DB::table('meta_accounts')->where('client_id', $clientId)->whereNotNull('ads_token')->value('ads_token');
        if (! $token) {
            return null;
        }
        try {
            $token = Crypt::decryptString($token);
        } catch (Throwable) {
            // stored in clear
        }
        try {
            return Http::get(rtrim(config('services.whatsapp.graph_base'), '/')."/$adId", ['fields' => 'campaign_id', 'access_token' => $token])->json('campaign_id');
        } catch (Throwable) {
            return null;
        }
    }
}
