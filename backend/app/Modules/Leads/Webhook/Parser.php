<?php

namespace App\Modules\Leads\Webhook;

use App\Modules\Leads\Support\Funnel;
use Carbon\CarbonImmutable;

// Provider payload parsing (Meta Cloud API / Evolution / Green-API). Pure. Every parser returns an inbound message:
// ['jid','text','ts'(Carbon),'externalId','fromMe','referral'] or null when the item is not a 1:1 chat message.
class Parser
{
    private static function ts(mixed $seconds): CarbonImmutable
    {
        return is_numeric($seconds) && (float) $seconds > 0 ? CarbonImmutable::createFromTimestamp((int) $seconds) : CarbonImmutable::now();
    }

    /** The referral block Meta attaches to a message that came from an ad. */
    public static function metaReferral(array $message): ?array
    {
        $ref = $message['referral'] ?? $message['context']['referral'] ?? null;
        if (! is_array($ref)) {
            return null;
        }

        return [
            'ctwaClid' => $ref['ctwa_clid'] ?? $ref['ctwaClid'] ?? null,
            'adId' => ($ref['source_type'] ?? null) === 'ad' ? ($ref['source_id'] ?? null) : null,
            'sourceType' => $ref['source_type'] ?? null,
            'headline' => $ref['headline'] ?? null,
            'clickTs' => ! empty($ref['click_timestamp']) ? (int) $ref['click_timestamp'] : null,
        ];
    }

    public static function meta(array $message): array
    {
        $type = $message['type'] ?? null;
        $text = $type === 'text'
            ? ($message['text']['body'] ?? '')
            : (($message['button']['text'] ?? '') ?: ($message['interactive']['list_reply']['title'] ?? '') ?: "[$type]");

        return [
            'jid' => (string) ($message['from'] ?? ''),
            'text' => (string) $text,
            'ts' => self::ts($message['timestamp'] ?? null),
            'externalId' => $message['id'] ?? null,
            'fromMe' => false,
            'referral' => self::metaReferral($message),
        ];
    }

    /** One messages.upsert item; null for groups, broadcasts, status, or an unresolved @lid id. */
    public static function evolution(mixed $d): ?array
    {
        if (! is_array($d)) {
            return null;
        }
        $key = $d['key'] ?? [];
        // Prefer the real phone JID when WhatsApp hides it behind a @lid id.
        $jid = '';
        foreach ([$key['remoteJid'] ?? null, $key['remoteJidAlt'] ?? null, $key['senderPn'] ?? null] as $j) {
            if (is_string($j) && str_ends_with($j, '@s.whatsapp.net')) {
                $jid = $j;
                break;
            }
        }
        if ($jid === '') {
            return null;
        }
        $msg = $d['message'] ?? [];
        $text = $msg['conversation'] ?? $msg['extendedTextMessage']['text'] ?? $msg['imageMessage']['caption'] ?? $msg['videoMessage']['caption']
            ?? $msg['buttonsResponseMessage']['selectedDisplayText'] ?? $msg['listResponseMessage']['title'] ?? '['.($d['messageType'] ?? 'message').']';
        $ad = Funnel::adContext($msg) ?? Funnel::adContext($d);

        return [
            'jid' => $jid,
            'text' => (string) $text,
            'ts' => self::ts($d['messageTimestamp'] ?? null),
            'externalId' => $key['id'] ?? null,
            'fromMe' => (bool) ($key['fromMe'] ?? false),
            'referral' => $ad ? ['ctwaClid' => $ad['ctwaClid'], 'adId' => $ad['adId'], 'sourceType' => 'ad', 'headline' => $ad['headline'], 'clickTs' => null] : null,
        ];
    }

    /** An incoming/outgoing chat message; null for other notifications, groups, broadcasts, status. */
    public static function green(array $body): ?array
    {
        $type = $body['typeWebhook'] ?? null;
        $fromMe = $type === 'outgoingMessageReceived';
        if ($type !== 'incomingMessageReceived' && ! $fromMe) {
            return null;
        }
        $chatId = (string) ($body['senderData']['chatId'] ?? '');
        if (! str_ends_with($chatId, '@c.us')) {
            return null;
        }
        $md = $body['messageData'] ?? [];
        $text = $md['textMessageData']['textMessage'] ?? $md['extendedTextMessageData']['text'] ?? $md['fileMessageData']['caption'] ?? '['.($md['typeMessage'] ?? 'message').']';

        return [
            'jid' => $chatId,
            'text' => (string) $text,
            'ts' => self::ts($body['timestamp'] ?? null),
            'externalId' => $body['idMessage'] ?? null,
            'fromMe' => $fromMe,
            'referral' => null,
        ];
    }
}
