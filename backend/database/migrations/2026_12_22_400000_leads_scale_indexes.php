<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Hot paths at ~1000 accounts: webhook lead lookup, follow-up scan, per-line stats, sent-conversion counts.
// (conversations(client_id,last_message_at), messages(conversation_id,created_at), leads(client_id,created_at) and
// whatsapp_numbers(phone_number_id) already exist from the base migrations.)
return new class extends Migration
{
    private const INDEXES = [
        'leads_client_phone_idx' => 'leads (client_id, sender_phone_hash, created_at)',
        'leads_line_idx' => 'leads (whatsapp_number_id)',
        'whatsapp_numbers_client_idx' => 'whatsapp_numbers (client_id)',
        'conversations_line_idx' => 'conversations (whatsapp_number_id)',
        'conversations_followup_idx' => "conversations (client_id, last_outbound_at) WHERE agent_status = 'ai_active'",
        'conversion_events_sent_idx' => 'conversion_events (client_id, status, sent_at)',
        'ai_settings_followup_idx' => 'ai_agent_settings (client_id) WHERE enabled AND follow_up_enabled',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $def) {
            DB::unprepared("CREATE INDEX IF NOT EXISTS $name ON $def");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::unprepared("DROP INDEX IF EXISTS $name");
        }
    }
};
