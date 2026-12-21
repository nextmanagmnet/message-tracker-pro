<?php

namespace App\Modules\Leads\Support;

use App\Modules\Leads\Models\Conversation;
use App\Modules\Leads\Models\Message;
use App\Modules\Leads\Models\WhatsappNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

// Sends a WhatsApp message on behalf of the business (AI replies, follow-ups, owner replies from the app).
// Only Evolution (QR) lines can send; Meta Cloud API / Green-API lines are receive-only here.
class WhatsAppSender
{
    public function __construct(private Evolution $evo) {}

    public function text(string $conversationId, string $text, bool $humanDelay = false, string $author = 'ai'): bool
    {
        return $this->send($conversationId, $author, $text, 'sendText', fn ($jid) => ['number' => $jid, 'text' => $text], $humanDelay);
    }

    public function media(string $conversationId, string $url, string $mediatype, string $caption): bool
    {
        return $this->send($conversationId, 'ai', "[$mediatype] $caption", 'sendMedia',
            fn ($jid) => ['number' => $jid, 'mediatype' => $mediatype, 'media' => $url, 'caption' => $caption]);
    }

    private function send(string $conversationId, string $author, string $text, string $endpoint, callable $body, bool $humanDelay = false): bool
    {
        $conv = Conversation::find($conversationId);
        $line = $conv?->whatsapp_number_id ? WhatsappNumber::find($conv->whatsapp_number_id) : null;
        $jid = DB::table('conversation_contacts')->where('conversation_id', $conversationId)->value('contact_jid');
        if (! $conv || ! $line || ! $jid) {
            return false;
        }
        if ($line->waba_id !== 'evolution' || ! $this->evo->configured()) {
            Log::warning("Sending not supported for {$line->waba_id} lines");

            return false;
        }

        // Placeholder first so the webhook's echo of our own message isn't mistaken for the owner typing.
        $row = Message::create(['conversation_id' => $conversationId, 'client_id' => $conv->client_id, 'direction' => 'out',
            'author' => $author, 'text' => $text, 'external_id' => 'pending:'.Str::uuid()]);
        if ($humanDelay) {
            usleep(random_int(2_000_000, 6_000_000));
        }
        try {
            $d = $this->evo->call('POST', "/message/$endpoint/{$line->phone_number_id}", $body(explode('@', $jid)[0]));
        } catch (\Throwable) {
            $row->delete();

            return false;
        }
        // The webhook echo may have already claimed the id; ignore the unique conflict then.
        if (! empty($d['key']['id']) && ! Message::where('external_id', $d['key']['id'])->exists()) {
            $row->update(['external_id' => $d['key']['id']]);
        }
        if ($endpoint === 'sendText') {
            $conv->update(['last_outbound_at' => now(), 'last_message_at' => now()]);
        }

        return true;
    }
}
