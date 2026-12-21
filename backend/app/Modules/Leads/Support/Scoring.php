<?php

namespace App\Modules\Leads\Support;

// Lead quality / fraud score (0-100) plus the signals behind it (port of _shared/scoring.ts).
class Scoring
{
    private const LOW_INTENT = [
        '/^(hi|hello|hey|ola|hola|ok|okay|yes|no|sure|thanks|thank you|salam|مرحبا|السلام عليكم)[!.?\s]*$/iu',
        '/^\d+$/',
        '/^[!?.,\-_*]+$/',
    ];

    private const INTENT_WORDS = ['price', 'cost', 'how much', 'available', 'book', 'booking', 'appointment', 'order', 'buy', 'delivery', 'interested',
        'quote', 'need', 'want', 'when', 'where', 'size', 'color', 'stock', 'info', 'details', 'سعر', 'كم', 'حجز', 'متوفر', 'توصيل', 'اريد', 'أريد', 'معلومات'];

    /**
     * @param  array{message:string,hasReferral:bool,ctwaClid:?string,clickToMessageSeconds:?int,clientVelocity10m:int,senderLeadCount:int,senderDistinctSources:int,duplicateMessageText:bool}  $in
     * @return array{score:int,isReal:bool,status:string,signals:array}
     */
    public static function scoreLead(array $in): array
    {
        $text = trim($in['message'] ?? '');
        $lower = mb_strtolower($text);
        $words = count(array_filter(preg_split('/\s+/u', $text) ?: [], fn ($w) => mb_strlen($w) > 2));
        $len = mb_strlen($text);
        $score = 50;

        // Same character set as JS \p{Extended_Pictographic}|\p{Emoji_Component} (digits included).
        $emojiOnly = $len > 0 && preg_match('/^[\p{Extended_Pictographic}0-9#*\x{200D}\x{FE0F}\x{20E3}\x{1F3FB}-\x{1F3FF}\x{1F1E6}-\x{1F1FF}\x{1F9B0}-\x{1F9B3}\x{E0020}-\x{E007F}\s\x{2600}-\x{27BF}]+$/u', $text);
        $tooShort = $len <= 6;
        $lowIntent = (bool) array_filter(self::LOW_INTENT, fn ($p) => preg_match($p, $text));
        $hasIntent = (bool) array_filter(self::INTENT_WORDS, fn ($w) => str_contains($lower, $w));
        $hasQuestion = (bool) preg_match('/\?|\x{061F}/u', $text);

        $emojiOnly && $score -= 40;
        $tooShort && $score -= 25;
        $lowIntent && $score -= 30;
        $words >= 2 && $score += 10;
        $words >= 5 && $score += 5;
        $hasIntent && $score += 20;
        $hasQuestion && $score += 5;

        $signals = ['content' => [
            'length' => $len, 'words' => $words, 'emoji_only' => (bool) $emojiOnly, 'too_short' => $tooShort,
            'low_intent_phrase' => $lowIntent, 'has_intent_keyword' => $hasIntent, 'has_question' => $hasQuestion,
        ]];

        if ($in['hasReferral'] && $in['ctwaClid']) {
            $score += 25;
        } elseif ($in['hasReferral']) {
            $score += 10;
        } else {
            $score -= 10; // organic / unattributable traffic
        }
        $signals['attribution'] = ['has_referral' => $in['hasReferral'], 'has_ctwa_clid' => (bool) $in['ctwaClid']];

        $gap = $in['clickToMessageSeconds'];
        if ($gap !== null) {
            if ($gap < 2) {
                $score -= 30; // impossibly fast: automation
            } elseif ($gap < 5) {
                $score -= 10;
            } elseif ($gap <= 900) {
                $score += 10;
            } elseif ($gap > 86400) {
                $score -= 5;
            }
        }
        $signals['timing'] = ['click_to_message_seconds' => $gap];

        if ($in['clientVelocity10m'] > 30) {
            $score -= 30;
        } elseif ($in['clientVelocity10m'] > 15) {
            $score -= 15;
        }
        if ($in['senderLeadCount'] >= 5) {
            $score -= 25;
        } elseif ($in['senderLeadCount'] >= 2) {
            $score -= 10;
        }
        $in['senderDistinctSources'] >= 3 && $score -= 15;
        $in['duplicateMessageText'] && $score -= 20;
        $signals['behaviour'] = [
            'client_velocity_10m' => $in['clientVelocity10m'], 'sender_lead_count' => $in['senderLeadCount'],
            'sender_distinct_sources' => $in['senderDistinctSources'], 'duplicate_message_text' => $in['duplicateMessageText'],
        ];

        $score = max(0, min(100, $score));
        $isReal = $score >= 60 && ! $emojiOnly && ! $tooShort && ! $lowIntent;
        // Trash only on hard junk; a plain "Hello" from a new phone is a new lead, the AI analyzer decides later.
        $hardJunk = $emojiOnly || $in['clientVelocity10m'] > 15 || $in['senderLeadCount'] >= 5 || $in['duplicateMessageText'] || ($gap !== null && $gap < 2);

        return ['score' => $score, 'isReal' => $isReal, 'status' => $isReal ? 'verified' : ($score < 35 && $hardJunk ? 'trash' : 'pending'), 'signals' => $signals];
    }
}
