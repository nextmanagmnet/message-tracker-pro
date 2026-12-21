<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Leads module: WhatsApp lines, leads (funnel stage + order), conversations/messages, the conversion log sent to
// TikTok/Meta, AI agent settings. Same table/column names as Supabase so data imports as is.
// tenant_id is the legacy column (holds agency_id); kept nullable, no FK.
return new class extends Migration
{
    public function up(): void
    {
        // Per-client order settings read by the funnel (Client model belongs to core, so columns are added here).
        foreach ([
            'order_marker' => fn (Blueprint $t) => $t->text('order_marker')->default('ORDER CONFIRMED'),
            'purchase_trigger' => fn (Blueprint $t) => $t->string('purchase_trigger')->default('confirmation'),
            'delivery_marker' => fn (Blueprint $t) => $t->text('delivery_marker')->default('ORDER DELIVERED'),
            'return_marker' => fn (Blueprint $t) => $t->text('return_marker')->default('ORDER RETURNED'),
            'default_order_value' => fn (Blueprint $t) => $t->decimal('default_order_value', 14, 2)->nullable(),
            'default_order_currency' => fn (Blueprint $t) => $t->char('default_order_currency', 3)->nullable(),
        ] as $col => $def) {
            if (! Schema::hasColumn('clients', $col)) {
                Schema::table('clients', fn (Blueprint $t) => $def($t));
            }
        }

        Schema::create('whatsapp_numbers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained()->cascadeOnDelete();
            $t->uuid('tenant_id')->nullable();
            $t->text('phone_number');
            $t->text('phone_number_id')->unique(); // Meta phone id, or the Evolution instance name
            $t->text('waba_id');                   // 'evolution' / 'green-api' for QR lines
            $t->string('status')->default('pending');
            $t->timestamps();
        });

        // leads: the Ads migration (which runs first) may already have created a minimal table. Create it if absent, then
        // add whatever columns are still missing, so both orders give the same table.
        if (! Schema::hasTable('leads')) {
            Schema::create('leads', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('client_id')->constrained()->cascadeOnDelete();
                $t->timestampTz('created_at')->useCurrent();
            });
        }
        $cols = [
            'tenant_id' => fn ($t) => $t->uuid('tenant_id')->nullable(),
            'whatsapp_number_id' => fn ($t) => $t->uuid('whatsapp_number_id')->nullable(),
            'sender_phone_hash' => fn ($t) => $t->text('sender_phone_hash')->nullable(),
            'ttclid' => fn ($t) => $t->text('ttclid')->nullable(),
            'fbclid' => fn ($t) => $t->text('fbclid')->nullable(),
            'ctwa_clid' => fn ($t) => $t->text('ctwa_clid')->nullable(),
            'source_id' => fn ($t) => $t->text('source_id')->nullable(),
            'source_type' => fn ($t) => $t->text('source_type')->nullable(),
            'referral_headline' => fn ($t) => $t->text('referral_headline')->nullable(),
            'attribution_source' => fn ($t) => $t->text('attribution_source')->default('none'),
            'first_message' => fn ($t) => $t->text('first_message')->nullable(),
            'status' => fn ($t) => $t->string('status')->default('pending'),
            'is_real' => fn ($t) => $t->boolean('is_real')->default(false),
            'quality_score' => fn ($t) => $t->integer('quality_score')->default(0),
            'quality_signals' => fn ($t) => $t->jsonb('quality_signals')->default('{}'),
            'is_repeat_lead' => fn ($t) => $t->boolean('is_repeat_lead')->default(false),
            'message_received_at' => fn ($t) => $t->timestampTz('message_received_at')->nullable(),
            'click_to_message_seconds' => fn ($t) => $t->integer('click_to_message_seconds')->nullable(),
            'stage' => fn ($t) => $t->string('stage')->default('new'),
            'stage_suggestion' => fn ($t) => $t->string('stage_suggestion')->nullable(),
            'stage_confidence' => fn ($t) => $t->float('stage_confidence')->nullable(),
            'stage_evidence' => fn ($t) => $t->text('stage_evidence')->nullable(),
            'stage_updated_at' => fn ($t) => $t->timestampTz('stage_updated_at')->nullable(),
            'order_value' => fn ($t) => $t->decimal('order_value', 14, 2)->nullable(),
            'order_currency' => fn ($t) => $t->text('order_currency')->nullable(),
            'order_status' => fn ($t) => $t->string('order_status')->nullable(),
            'order_confirmed_at' => fn ($t) => $t->timestampTz('order_confirmed_at')->nullable(),
            'delivered_at' => fn ($t) => $t->timestampTz('delivered_at')->nullable(),
            'returned_at' => fn ($t) => $t->timestampTz('returned_at')->nullable(),
            'ad_platform' => fn ($t) => $t->string('ad_platform')->nullable(),
            'campaign_id' => fn ($t) => $t->text('campaign_id')->nullable(),
            'ad_id' => fn ($t) => $t->text('ad_id')->nullable(),
        ];
        foreach ($cols as $name => $def) {
            if (! Schema::hasColumn('leads', $name)) {
                Schema::table('leads', fn (Blueprint $t) => $def($t));
            }
        }
        DB::statement('CREATE INDEX IF NOT EXISTS leads_client_created_idx ON leads (client_id, created_at)');
        DB::statement('CREATE INDEX IF NOT EXISTS leads_client_stage_idx ON leads (client_id, stage)');
        DB::statement('CREATE INDEX IF NOT EXISTS leads_phone_hash_idx ON leads (sender_phone_hash)');
        DB::statement('CREATE INDEX IF NOT EXISTS leads_ctwa_clid_idx ON leads (ctwa_clid)');
        DB::statement('ALTER TABLE leads ADD CONSTRAINT leads_whatsapp_number_fk FOREIGN KEY (whatsapp_number_id) REFERENCES whatsapp_numbers (id) ON DELETE SET NULL');

        Schema::create('conversations', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('client_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('whatsapp_number_id')->nullable()->constrained('whatsapp_numbers')->nullOnDelete();
            $t->foreignUuid('lead_id')->nullable()->unique()->constrained('leads')->cascadeOnDelete();
            $t->timestampTz('last_inbound_at')->nullable();
            $t->timestampTz('last_outbound_at')->nullable();
            $t->timestampTz('last_message_at')->nullable();
            $t->timestampTz('analyzed_at')->nullable();
            $t->string('agent_status')->default('off');
            $t->integer('follow_up_count')->default(0);
            $t->timestampTz('last_follow_up_at')->nullable();
            $t->foreignUuid('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampTz('assigned_at')->nullable();
            $t->timestampTz('first_reply_at')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['client_id', 'last_message_at']);
            $t->index(['client_id', 'assigned_to']);
        });

        Schema::create('messages', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('conversation_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('client_id')->constrained()->cascadeOnDelete();
            $t->string('direction');
            $t->string('author');
            $t->text('text')->nullable();
            $t->text('external_id')->nullable()->unique(); // duplicate webhook deliveries collide here
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['conversation_id', 'created_at']);
        });

        // Raw WhatsApp ids: needed to reply, never returned by any endpoint.
        Schema::create('conversation_contacts', function (Blueprint $t) {
            $t->foreignUuid('conversation_id')->primary()->constrained()->cascadeOnDelete();
            $t->text('contact_jid');
        });

        if (! Schema::hasTable('conversion_events')) { // the Ads migration normally creates it first
            Schema::create('conversion_events', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('client_id')->constrained()->cascadeOnDelete();
                $t->foreignUuid('lead_id')->constrained()->cascadeOnDelete();
                $t->string('platform');
                $t->text('event_name');
                $t->string('stage');
                $t->decimal('value', 14, 2)->nullable();
                $t->char('currency', 3)->nullable();
                $t->text('event_id')->unique(); // <lead>:<stage>:<platform>: each event is sent once
                $t->string('status')->default('pending');
                $t->jsonb('response')->nullable();
                $t->integer('attempts')->default(0);
                $t->timestampTz('sent_at')->nullable();
                $t->timestampTz('created_at')->useCurrent();
                $t->index(['client_id', 'created_at']);
            });
        }

        Schema::create('ai_agent_settings', function (Blueprint $t) {
            $t->foreignUuid('client_id')->primary()->constrained()->cascadeOnDelete();
            $t->boolean('enabled')->default(false);
            $t->text('business_knowledge')->nullable();
            $t->text('tone')->nullable();
            $t->text('qualifying_questions')->nullable();
            $t->text('handoff_rules')->nullable();
            $t->boolean('follow_up_enabled')->default(false);
            $t->integer('follow_up_delay_hours')->default(24);
            $t->integer('follow_up_max')->default(2);
            $t->integer('allowed_hours_start')->default(9);
            $t->integer('allowed_hours_end')->default(21);
            $t->text('timezone')->default('Asia/Riyadh');
            $t->text('tone_profile')->nullable();
            $t->integer('tone_sample_size')->nullable();
            $t->timestampTz('tone_updated_at')->nullable();
            $t->timestampTz('updated_at')->useCurrent();
        });

        if (! Schema::hasTable('products')) { // catalog the AI agent reads; shared with whoever ports catalog-import
            Schema::create('products', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('client_id')->constrained()->cascadeOnDelete();
                $t->text('name');
                $t->text('description')->nullable();
                $t->decimal('price', 12, 2)->nullable();
                $t->text('currency')->default('USD');
                $t->boolean('in_stock')->default(true);
                $t->jsonb('images')->default('[]');
                $t->jsonb('videos')->default('[]');
                $t->timestampTz('created_at')->useCurrent();
            });
        }

        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('agency_id')->constrained()->cascadeOnDelete();
                $t->foreignUuid('client_id')->nullable()->constrained()->cascadeOnDelete();
                $t->text('type');
                $t->text('title');
                $t->text('body')->nullable();
                $t->jsonb('data')->default('{}');
                $t->timestampTz('read_at')->nullable();
                $t->timestampTz('created_at')->useCurrent();
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            foreach ([
                "whatsapp_numbers ADD CONSTRAINT whatsapp_numbers_status_chk CHECK (status IN ('connected','disconnected','pending'))",
                "leads ADD CONSTRAINT leads_status_chk CHECK (status IN ('verified','pending','trash'))",
                "conversations ADD CONSTRAINT conversations_agent_status_chk CHECK (agent_status IN ('off','ai_active','handed_off','opted_out'))",
                "messages ADD CONSTRAINT messages_direction_chk CHECK (direction IN ('in','out'))",
                "messages ADD CONSTRAINT messages_author_chk CHECK (author IN ('lead','owner','ai'))",
                'ai_agent_settings ADD CONSTRAINT ai_follow_up_delay_chk CHECK (follow_up_delay_hours >= 1)',
                'ai_agent_settings ADD CONSTRAINT ai_follow_up_max_chk CHECK (follow_up_max BETWEEN 0 AND 5)',
                'ai_agent_settings ADD CONSTRAINT ai_hours_start_chk CHECK (allowed_hours_start BETWEEN 0 AND 23)',
                'ai_agent_settings ADD CONSTRAINT ai_hours_end_chk CHECK (allowed_hours_end BETWEEN 1 AND 24)',
            ] as $c) {
                DB::statement("ALTER TABLE $c");
            }
            // Individual accounts connect one WhatsApp number (the whatsapp_numbers branch of wob_enforce_individual_limits).
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION wob_whatsapp_limit() RETURNS trigger LANGUAGE plpgsql AS $$
                DECLARE _agency uuid; _type text; _count int;
                BEGIN
                  IF NEW.status = 'disconnected' THEN RETURN NEW; END IF;
                  SELECT c.agency_id INTO _agency FROM clients c WHERE c.id = NEW.client_id;
                  SELECT a.account_type INTO _type FROM agencies a WHERE a.id = _agency;
                  IF _type IS DISTINCT FROM 'individual' THEN RETURN NEW; END IF;
                  SELECT count(*) INTO _count FROM whatsapp_numbers w JOIN clients c ON c.id = w.client_id
                    WHERE c.agency_id = _agency AND w.id <> NEW.id AND w.phone_number_id <> NEW.phone_number_id AND w.status <> 'disconnected';
                  IF _count >= 1 THEN RAISE EXCEPTION 'WOB_LIMIT: whatsapp' USING HINT = 'Individual accounts can connect only one WhatsApp number.'; END IF;
                  RETURN NEW;
                END $$;
                CREATE TRIGGER wob_limits_whatsapp_numbers BEFORE INSERT OR UPDATE OF status, client_id ON whatsapp_numbers
                FOR EACH ROW EXECUTE FUNCTION wob_whatsapp_limit();
            SQL);
            // Cron pickup: chats with messages newer than their last analysis.
            DB::statement('CREATE INDEX conversations_needs_analysis_idx ON conversations (last_message_at) WHERE analyzed_at IS NULL OR analyzed_at < last_message_at');
            // First reply (human or AI) stamps the conversation once, for reply-time tracking.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION set_first_reply_at() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                  IF NEW.direction = 'out' THEN
                    UPDATE conversations SET first_reply_at = NEW.created_at WHERE id = NEW.conversation_id AND first_reply_at IS NULL;
                  END IF;
                  RETURN NEW;
                END $$;
                CREATE TRIGGER messages_first_reply AFTER INSERT ON messages FOR EACH ROW EXECUTE FUNCTION set_first_reply_at();
            SQL);
        }
    }

    public function down(): void
    {
        // leads, products and conversion_events are shared with the Ads migration, which drops them on its own rollback.
        foreach (['notifications', 'ai_agent_settings', 'conversation_contacts', 'messages', 'conversations'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('leads', fn (Blueprint $t) => $t->dropForeign('leads_whatsapp_number_fk'));
        Schema::dropIfExists('whatsapp_numbers');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS set_first_reply_at()');
            DB::statement('DROP FUNCTION IF EXISTS wob_whatsapp_limit()');
        }
    }
};
