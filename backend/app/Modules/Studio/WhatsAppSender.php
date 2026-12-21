<?php

namespace App\Modules\Studio;

use RuntimeException;

// Fake (records in memory) unless STUDIO_WHATSAPP_REAL=1; the real Cloud API call is deliberately not written yet (as in Supabase).
class WhatsAppSender
{
    /** @var array<int, array{to: string, body: string}> */
    public static array $sent = [];

    public function sendText(string $toE164, string $body): void
    {
        if (config('studio.whatsapp_real')) {
            throw new RuntimeException('WhatsApp sender not configured');
        }
        self::$sent[] = ['to' => $toE164, 'body' => $body];
    }
}
