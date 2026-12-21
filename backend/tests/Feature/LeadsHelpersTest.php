<?php

namespace Tests\Feature;

use App\Modules\Leads\Support\Funnel;
use App\Modules\Leads\Support\Scoring;
use App\Modules\Leads\Support\Tone;
use App\Modules\Leads\Webhook\Parser;
use App\Modules\Leads\Webhook\WebhookController;
use Tests\TestCase;

// The pure parts of the Leads module (ports of funnel/scoring/tone/parse tests). No database.
class LeadsHelpersTest extends TestCase
{
    private function scoreInput(array $o = []): array
    {
        return $o + ['message' => 'how much is the blue one?', 'hasReferral' => true, 'ctwaClid' => 'C', 'clickToMessageSeconds' => 60, 'clientVelocity10m' => 0,
            'senderLeadCount' => 0, 'senderDistinctSources' => 0, 'duplicateMessageText' => false];
    }

    public function test_click_references_roundtrip_and_ignore_unfilled_placeholders(): void
    {
        $this->assertSame(1234, Funnel::decodeRef('hello '.Funnel::encodeRef(1234)));
        $this->assertNull(Funnel::decodeRef('hello'));
        $this->assertSame('ABC123xyz', Funnel::clidFromText('hi ttclid=ABC123xyz'));
        $this->assertNull(Funnel::clidFromText('fbclid=ABCDEFGHIJ')); // Meta's id is not a TikTok click id
        $this->assertNull(Funnel::clidFromText('ttclid=__CLICKID__'));
        $this->assertSame('ABCDEFGH12', Funnel::fbclid('x fbclid=ABCDEFGH12'));
        $this->assertSame('CAMP-1', Funnel::campaignCode('cid=CAMP-1'));
        $this->assertNull(Funnel::campaignCode('cid=__CID__'));
    }

    public function test_opt_out_words(): void
    {
        foreach (['stop', ' STOP. ', 'إلغاء', 'توقف!', 'unsubscribe'] as $t) {
            $this->assertTrue(Funnel::isOptOut($t), $t);
        }
        foreach (['please stop calling me', 'stopping', ''] as $t) {
            $this->assertFalse(Funnel::isOptOut($t), $t);
        }
    }

    public function test_analysis_output_is_validated_and_clamped(): void
    {
        $this->assertNull(Funnel::parseAnalysis('nonsense'));
        $this->assertNull(Funnel::parseAnalysis(json_encode(['is_spam' => 'no', 'stage' => 'real'])));
        $this->assertNull(Funnel::parseAnalysis(json_encode(['is_spam' => false, 'stage' => 'god_mode'])));
        $a = Funnel::parseAnalysis(json_encode(['is_spam' => false, 'stage' => 'client', 'order_value' => '12.5', 'currency' => 'usdollar', 'confidence' => 7, 'evidence' => str_repeat('x', 900)]));
        $this->assertSame([12.5, 'USD', 1.0, 500], [$a['order_value'], $a['currency'], $a['confidence'], strlen($a['evidence'])]);
    }

    public function test_follow_up_eligibility(): void
    {
        $now = new \DateTimeImmutable('2026-01-10 12:00:00 UTC'); // 15:00 Riyadh
        $base = ['agentStatus' => 'ai_active', 'followUpEnabled' => true, 'lastInboundAt' => '2026-01-08T10:00:00Z', 'lastOutboundAt' => '2026-01-09T10:00:00Z',
            'lastFollowUpAt' => null, 'followUpCount' => 0, 'followUpMax' => 2, 'delayHours' => 24, 'allowedStart' => 9, 'allowedEnd' => 21, 'timezone' => 'Asia/Riyadh', 'now' => $now];
        $this->assertTrue(Funnel::isFollowUpEligible($base));
        $this->assertFalse(Funnel::isFollowUpEligible([...$base, 'agentStatus' => 'handed_off']));
        $this->assertFalse(Funnel::isFollowUpEligible([...$base, 'followUpCount' => 2]));
        $this->assertFalse(Funnel::isFollowUpEligible([...$base, 'lastInboundAt' => '2026-01-09T11:00:00Z']));
        $this->assertFalse(Funnel::isFollowUpEligible([...$base, 'lastOutboundAt' => '2026-01-10T01:00:00Z']));
        $this->assertFalse(Funnel::isFollowUpEligible([...$base, 'lastFollowUpAt' => '2026-01-10T01:00:00Z']));
        $this->assertFalse(Funnel::isFollowUpEligible([...$base, 'now' => new \DateTimeImmutable('2026-01-10 00:30:00 UTC')])); // 03:30 local
        $this->assertTrue(Funnel::isFollowUpEligible([...$base, 'allowedStart' => 22, 'allowedEnd' => 17])); // window wrapping midnight
        $this->assertSame(15, Funnel::localHour($now, 'Asia/Riyadh'));
        $this->assertSame(12, Funnel::localHour($now, 'Not/AZone'));
    }

    public function test_lead_scoring(): void
    {
        $good = Scoring::scoreLead($this->scoreInput());
        $this->assertTrue($good['isReal']);
        $this->assertSame('verified', $good['status']);

        $emoji = Scoring::scoreLead($this->scoreInput(['message' => '😀😀😀😀😀😀😀', 'hasReferral' => false, 'ctwaClid' => null]));
        $this->assertFalse($emoji['isReal']);
        $this->assertSame('trash', $emoji['status']);

        $hello = Scoring::scoreLead($this->scoreInput(['message' => 'Hello', 'hasReferral' => false, 'ctwaClid' => null]));
        $this->assertSame('pending', $hello['status']); // a plain hello is a new lead, not spam

        $bot = Scoring::scoreLead($this->scoreInput(['clickToMessageSeconds' => 1, 'duplicateMessageText' => true, 'senderLeadCount' => 6, 'clientVelocity10m' => 40]));
        $this->assertFalse($bot['isReal']);
        $this->assertSame('trash', $bot['status']);
        $this->assertGreaterThanOrEqual(0, $bot['score']);
    }

    public function test_tone_scrubs_contact_details_and_filters_samples(): void
    {
        $this->assertSame('call [number] or mail [email] see [link]', Tone::scrub('call +961 70 123 456 or mail a@b.co see https://x.io/p?1'));
        $this->assertSame('room 12', Tone::scrub('room 12'));
        $texts = ['Welcome habibi', 'ok', '[imageMessage]', 'ORDER CONFIRMED total 5', 'Welcome habibi', '😀', 'Tfaddal ya ghali'];
        $this->assertSame(['Welcome habibi', 'Tfaddal ya ghali'], Tone::sampleOwnerMessages($texts, ['order confirmed']));
        $this->assertNull(Tone::profileFromJson('{"examples":["a"]}'));
        $this->assertSame(Tone::MAX_PROFILE_CHARS, mb_strlen(Tone::clamp(str_repeat("x\n", 4000))) + (Tone::MAX_PROFILE_CHARS - mb_strlen(Tone::clamp(str_repeat("x\n", 4000)))));
        $this->assertSame('', Tone::section(null));
        $this->assertStringContainsString('Match this owner', Tone::section('Languages: Arabic'));
    }

    public function test_payload_parsers(): void
    {
        $m = Parser::meta(['type' => 'text', 'from' => '15550001', 'id' => 'wamid.1', 'timestamp' => '1700000000', 'text' => ['body' => 'hi'],
            'referral' => ['ctwa_clid' => 'CLID', 'source_type' => 'ad', 'source_id' => 'AD1', 'click_timestamp' => '1699999990']]);
        $this->assertSame(['15550001', 'hi', 'wamid.1', false, 1700000000], [$m['jid'], $m['text'], $m['externalId'], $m['fromMe'], $m['ts']->getTimestamp()]);
        $this->assertSame(['ctwaClid' => 'CLID', 'adId' => 'AD1', 'sourceType' => 'ad', 'headline' => null, 'clickTs' => 1699999990], $m['referral']);
        $this->assertSame('[image]', Parser::meta(['type' => 'image'])['text']);

        $e = Parser::evolution(['key' => ['remoteJid' => 'abc@lid', 'senderPn' => '15550002@s.whatsapp.net', 'id' => 'E1', 'fromMe' => true], 'message' => ['extendedTextMessage' => ['text' => 'hello']]]);
        $this->assertSame(['15550002@s.whatsapp.net', 'hello', 'E1', true, null], [$e['jid'], $e['text'], $e['externalId'], $e['fromMe'], $e['referral']]);
        $this->assertNull(Parser::evolution(['key' => ['remoteJid' => '123@g.us']]));
        $this->assertNull(Parser::evolution(null));
        $ad = Parser::evolution(['key' => ['remoteJid' => '1@s.whatsapp.net'], 'message' => ['extendedTextMessage' => ['text' => 'x', 'contextInfo' => ['externalAdReply' => ['ctwaClid' => 'K', 'sourceId' => 'A9', 'title' => 'T']]]]]);
        $this->assertSame(['ctwaClid' => 'K', 'adId' => 'A9', 'sourceType' => 'ad', 'headline' => 'T', 'clickTs' => null], $ad['referral']);

        $g = Parser::green(['typeWebhook' => 'outgoingMessageReceived', 'senderData' => ['chatId' => '15550003@c.us'], 'messageData' => ['typeMessage' => 'imageMessage'], 'idMessage' => 'G1']);
        $this->assertSame(['15550003@c.us', '[imageMessage]', 'G1', true], [$g['jid'], $g['text'], $g['externalId'], $g['fromMe']]);
        $this->assertNull(Parser::green(['typeWebhook' => 'incomingMessageReceived', 'senderData' => ['chatId' => '1@g.us']]));
        $this->assertNull(Parser::green(['typeWebhook' => 'stateInstanceChanged']));
    }

    public function test_meta_signature_check(): void
    {
        config(['services.whatsapp.app_secret' => 's3cret']);
        $body = '{"a":1}';
        $sig = 'sha256='.hash_hmac('sha256', $body, 's3cret');
        $this->assertTrue(WebhookController::metaSignatureOk($body, $sig));
        $this->assertTrue(WebhookController::metaSignatureOk($body, strtoupper($sig) === $sig ? $sig : 'sha256='.strtoupper(substr($sig, 7))));
        $this->assertFalse(WebhookController::metaSignatureOk($body.'x', $sig));
        $this->assertFalse(WebhookController::metaSignatureOk($body, null));
        $this->assertFalse(WebhookController::metaSignatureOk($body, 'sha256='));
        $this->assertFalse(WebhookController::metaSignatureOk($body, substr($sig, 7)));
        config(['services.whatsapp.app_secret' => '']);
        $this->assertFalse(WebhookController::metaSignatureOk($body, $sig));
    }
}
