<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Ads module tables, same names/columns as the Supabase ones so data imports as is.
// Tokens are stored as Laravel-encrypted text (models use the 'encrypted' cast); import must re-encrypt them.
// Tables shared with other modules (leads, integration_jobs, bc_connections, bc_accounts) are created only if absent.
return new class extends Migration
{
    private function pk(Blueprint $t): void
    {
        $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
    }

    private function client(Blueprint $t): void
    {
        $t->foreignUuid('client_id')->constrained()->cascadeOnDelete();
    }

    /** Schema::create that skips tables already there, so reruns and other modules' copies are safe. */
    private function make(string $table, \Closure $cb): void
    {
        if (! Schema::hasTable($table)) {
            Schema::create($table, $cb);
        }
    }

    public function up(): void
    {
        $this->make('tiktok_accounts', function (Blueprint $t) {
            $this->pk($t);
            $t->uuid('tenant_id')->nullable(); // agency id, kept for import parity
            $t->foreignUuid('client_id')->nullable()->constrained()->cascadeOnDelete();
            $t->text('advertiser_id');
            $t->text('advertiser_name')->nullable();
            $t->text('access_token');
            $t->text('refresh_token')->nullable();
            $t->timestampTz('token_expires_at')->nullable();
            $t->uuid('managed_by_agency_id')->nullable(); // set by the agency-links module
            $t->timestampTz('connected_at')->useCurrent();
            $t->timestampTz('updated_at')->useCurrent();
            $t->index('client_id');
        });
        DB::unprepared('DROP TRIGGER IF EXISTS wob_limits_tiktok_accounts ON tiktok_accounts');
        DB::unprepared('CREATE TRIGGER wob_limits_tiktok_accounts BEFORE INSERT OR UPDATE OF client_id ON tiktok_accounts FOR EACH ROW EXECUTE FUNCTION wob_enforce_individual_limits()');

        $this->make('tiktok_campaigns', function (Blueprint $t) {
            $this->pk($t);
            $t->uuid('tenant_id')->nullable();
            $t->foreignUuid('tiktok_account_id')->nullable()->constrained('tiktok_accounts')->cascadeOnDelete();
            $t->foreignUuid('client_id')->nullable()->constrained()->cascadeOnDelete();
            $t->text('campaign_id');
            $t->text('campaign_name');
            $t->decimal('spend', 12, 2)->default(0)->nullable();
            $t->integer('real_conversations')->default(0)->nullable();
            $t->integer('trash_conversations')->default(0)->nullable();
            $t->integer('clicks')->default(0)->nullable();
            $t->integer('impressions')->default(0)->nullable();
            $t->timestampsTz();
            $t->unique(['tenant_id', 'campaign_id']);
        });

        $this->make('tiktok_pixels', function (Blueprint $t) {
            $this->pk($t);
            $this->client($t);
            $t->text('pixel_code');
            $t->text('pixel_name')->nullable();
            $t->timestampsTz();
        });

        $this->make('meta_accounts', function (Blueprint $t) {
            $this->pk($t);
            $t->foreignUuid('client_id')->unique()->constrained()->cascadeOnDelete(); // one row per client
            $t->uuid('tenant_id')->nullable();
            $t->text('ad_account_id')->nullable();
            $t->text('ad_account_name')->nullable();
            $t->text('dataset_id')->nullable();
            $t->text('dataset_name')->nullable();
            $t->text('capi_token')->nullable();
            $t->text('ads_token')->nullable();
            $t->timestampTz('token_expires_at')->nullable();
            $t->timestampsTz();
        });

        $this->make('meta_campaigns', function (Blueprint $t) {
            $this->pk($t);
            $this->client($t);
            $t->foreignUuid('meta_account_id')->nullable()->constrained('meta_accounts')->cascadeOnDelete();
            $t->text('campaign_id');
            $t->text('campaign_name')->nullable();
            $t->decimal('spend', 20, 4)->default(0);
            $t->integer('clicks')->default(0);
            $t->integer('impressions')->default(0);
            $t->timestampTz('updated_at')->useCurrent();
            $t->unique(['client_id', 'campaign_id']);
        });

        $this->make('products', function (Blueprint $t) {
            $this->pk($t);
            $this->client($t);
            $t->text('name');
            $t->text('description')->nullable();
            $t->decimal('price', 12, 2)->nullable();
            $t->text('currency')->default('USD');
            $t->boolean('in_stock')->default(true);
            $t->jsonb('images')->default('[]'); // text[] in Supabase; json list here
            $t->jsonb('videos')->default('[]');
            $t->timestampTz('created_at')->useCurrent();
        });

        // leads: owned by the inbox module in practice; created here only if it does not exist yet.
        if (! Schema::hasTable('leads')) {
            $this->make('leads', function (Blueprint $t) {
                $this->pk($t);
                $t->uuid('tenant_id')->nullable();
                $t->foreignUuid('client_id')->nullable()->constrained()->cascadeOnDelete();
                $t->uuid('whatsapp_number_id')->nullable();
                $t->text('sender_phone_hash')->nullable();
                $t->text('ttclid')->nullable();
                $t->text('first_message')->nullable();
                $t->text('status')->default('pending');
                $t->boolean('is_real')->default(false);
                $t->timestampTz('created_at')->useCurrent();
            });
        }
        $lead = [
            'stage' => "TEXT NOT NULL DEFAULT 'new' CHECK (stage IN ('new','real','qualified','client','not_lead'))",
            'stage_suggestion' => "TEXT CHECK (stage_suggestion IN ('new','real','qualified','client','not_lead'))",
            'stage_confidence' => 'REAL', 'stage_evidence' => 'TEXT', 'order_value' => 'NUMERIC', 'order_currency' => 'TEXT',
            'ad_platform' => "TEXT CHECK (ad_platform IN ('tiktok','meta'))", 'campaign_id' => 'TEXT', 'ad_id' => 'TEXT',
            'stage_updated_at' => 'TIMESTAMPTZ', 'fbclid' => 'TEXT', 'ctwa_clid' => 'TEXT', 'message_received_at' => 'TIMESTAMPTZ',
            'order_status' => "TEXT CHECK (order_status IN ('confirmed','delivered','returned'))",
            'order_confirmed_at' => 'TIMESTAMPTZ', 'delivered_at' => 'TIMESTAMPTZ', 'returned_at' => 'TIMESTAMPTZ',
        ];
        foreach ($lead as $name => $def) {
            if (! Schema::hasColumn('leads', $name)) {
                DB::statement("ALTER TABLE leads ADD COLUMN {$name} {$def}");
            }
        }
        DB::statement('CREATE INDEX IF NOT EXISTS leads_client_stage_idx ON leads (client_id, stage)');
        DB::statement('CREATE INDEX IF NOT EXISTS leads_client_campaign_idx ON leads (client_id, ad_platform, campaign_id)');

        $this->make('conversion_events', function (Blueprint $t) {
            $this->pk($t);
            $this->client($t);
            $t->foreignUuid('lead_id')->constrained('leads')->cascadeOnDelete();
            $t->text('platform');
            $t->text('event_name');
            $t->text('stage');
            $t->decimal('value', 20, 4)->nullable();
            $t->text('currency')->nullable();
            $t->text('event_id')->unique(); // one event per (lead, stage, platform), ever
            $t->text('status')->default('pending');
            $t->jsonb('response')->nullable();
            $t->integer('attempts')->default(0);
            $t->timestampTz('sent_at')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index('lead_id');
        });
        DB::statement("ALTER TABLE conversion_events ADD CONSTRAINT conversion_events_platform_chk CHECK (platform IN ('tiktok','meta'))");
        DB::statement("ALTER TABLE conversion_events ADD CONSTRAINT conversion_events_status_chk CHECK (status IN ('pending','sent','failed','skipped'))");
        DB::statement("ALTER TABLE conversion_events ADD CONSTRAINT conversion_events_stage_chk CHECK (stage IN ('new','real','qualified','client','not_lead'))");
        DB::statement("CREATE INDEX IF NOT EXISTS conversion_events_retry_idx ON conversion_events (created_at) WHERE status IN ('pending','failed')");

        if (! Schema::hasTable('integration_jobs')) {
            $this->make('integration_jobs', function (Blueprint $t) {
                $this->pk($t);
                $t->text('job_name');
                $t->uuid('agency_id')->nullable();
                $t->uuid('client_id')->nullable();
                $t->text('status')->default('running');
                $t->jsonb('details')->default('{}');
                $t->text('error_message')->nullable();
                $t->timestampTz('started_at')->useCurrent();
                $t->timestampTz('finished_at')->nullable();
                $t->timestampsTz();
            });
        }

        // ad_clicks: written by the public /go bridge, read by the WhatsApp webhook, purged after 30 days.
        $this->make('ad_clicks', function (Blueprint $t) {
            $t->id();
            $t->text('ttclid')->nullable();
            $t->text('campaign_id')->nullable();
            $t->text('to_number')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index('created_at');
        });

        $this->make('ad_media', function (Blueprint $t) {
            $this->pk($t);
            $this->client($t);
            $t->text('kind');
            $t->text('storage_path')->nullable();
            $t->text('file_name')->nullable();
            $t->text('tiktok_video_id')->nullable();
            $t->text('tiktok_image_id')->nullable();
            $t->text('status')->default('uploaded');
            $t->text('error')->nullable();
            $t->timestampTz('created_at')->useCurrent();
        });
        DB::statement("ALTER TABLE ad_media ADD CONSTRAINT ad_media_kind_chk CHECK (kind IN ('video','image'))");
        DB::statement("ALTER TABLE ad_media ADD CONSTRAINT ad_media_status_chk CHECK (status IN ('uploaded','processing','ready','failed'))");

        $this->make('ad_launches', function (Blueprint $t) {
            $this->pk($t);
            $this->client($t);
            $t->uuid('created_by')->nullable();
            $t->text('status')->default('draft');
            $t->jsonb('params')->default('{}');
            $t->text('tiktok_campaign_id')->nullable();
            $t->text('tiktok_adgroup_id')->nullable();
            $t->jsonb('tiktok_ad_ids')->default('[]');
            $t->text('error')->nullable();
            $t->timestampsTz();
        });
        DB::statement("ALTER TABLE ad_launches ADD CONSTRAINT ad_launches_status_chk CHECK (status IN ('draft','launching','launched','failed'))");

        $this->make('tiktok_audiences', function (Blueprint $t) {
            $this->pk($t);
            $this->client($t);
            $t->text('name');
            $t->text('source');
            $t->text('tiktok_audience_id')->nullable();
            $t->text('tiktok_lookalike_id')->nullable();
            $t->integer('member_count')->nullable();
            $t->text('status')->default('pending');
            $t->text('error')->nullable();
            $t->timestampTz('last_synced_at')->nullable();
            $t->timestampTz('created_at')->useCurrent();
        });
        DB::statement("ALTER TABLE tiktok_audiences ADD CONSTRAINT tiktok_audiences_source_chk CHECK (source IN ('buyers','qualified'))");
        DB::statement("ALTER TABLE tiktok_audiences ADD CONSTRAINT tiktok_audiences_status_chk CHECK (status IN ('pending','syncing','ready','failed'))");

        $this->make('ad_recommendations', function (Blueprint $t) {
            $this->pk($t);
            $this->client($t);
            $t->text('platform')->default('tiktok');
            $t->text('level');
            $t->text('target_id');
            $t->text('kind');
            $t->text('title');
            $t->text('rationale');
            $t->jsonb('action')->default('{}');
            $t->text('status')->default('pending');
            $t->jsonb('result')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->timestampTz('decided_at')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->index(['client_id', 'status', 'created_at']);
        });
        DB::statement("ALTER TABLE ad_recommendations ADD CONSTRAINT ad_rec_platform_chk CHECK (platform IN ('tiktok','meta'))");
        DB::statement("ALTER TABLE ad_recommendations ADD CONSTRAINT ad_rec_level_chk CHECK (level IN ('campaign','adgroup','ad'))");
        DB::statement("ALTER TABLE ad_recommendations ADD CONSTRAINT ad_rec_kind_chk CHECK (kind IN ('pause','increase_budget','decrease_budget','switch_event','refresh_creative','other'))");
        DB::statement("ALTER TABLE ad_recommendations ADD CONSTRAINT ad_rec_status_chk CHECK (status IN ('pending','applied','dismissed','failed'))");

        $this->make('weekly_report_settings', function (Blueprint $t) {
            $t->foreignUuid('client_id')->primary()->constrained()->cascadeOnDelete();
            $t->boolean('enabled')->default(false);
            $t->text('phone')->nullable();
            $t->text('language')->default('en');
            $t->smallInteger('weekday')->default(1); // 0 = Sunday
            $t->smallInteger('hour')->default(9);
            $t->text('timezone')->default('Asia/Beirut');
            $t->timestampTz('last_sent_at')->nullable();
            $t->timestampTz('updated_at')->useCurrent();
        });
        DB::statement("ALTER TABLE weekly_report_settings ADD CONSTRAINT wrs_phone_chk CHECK (phone ~ '^\\+?[0-9]{8,15}$')");
        DB::statement("ALTER TABLE weekly_report_settings ADD CONSTRAINT wrs_lang_chk CHECK (language IN ('en','ar'))");
        DB::statement('ALTER TABLE weekly_report_settings ADD CONSTRAINT wrs_weekday_chk CHECK (weekday BETWEEN 0 AND 6)');
        DB::statement('ALTER TABLE weekly_report_settings ADD CONSTRAINT wrs_hour_chk CHECK (hour BETWEEN 0 AND 23)');

        // Business Center connection (one per agency) and the BC <-> ad account map. Shared with the funding module.
        if (! Schema::hasTable('bc_connections')) {
            $this->make('bc_connections', function (Blueprint $t) {
                $this->pk($t);
                $t->foreignUuid('agency_id')->unique()->constrained()->cascadeOnDelete();
                $t->text('bc_id')->nullable();
                $t->text('bc_name')->nullable();
                $t->text('access_token');
                $t->text('refresh_token')->nullable();
                $t->timestampTz('token_expires_at')->nullable();
                $t->decimal('max_transfer', 14, 2)->default(1000);
                $t->uuid('connected_by')->nullable();
                $t->timestampTz('connected_at')->useCurrent();
                $t->jsonb('selected_bc_ids')->nullable(); // text[] in Supabase; null = unrestricted, [] = must choose
            });
        }
        if (! Schema::hasTable('bc_accounts')) {
            $this->make('bc_accounts', function (Blueprint $t) {
                $t->foreignUuid('agency_id')->constrained()->cascadeOnDelete();
                $t->text('bc_id');
                $t->text('bc_name')->nullable();
                $t->text('advertiser_id');
                $t->text('advertiser_name')->nullable();
                $t->timestampTz('updated_at')->useCurrent();
                $t->unique(['agency_id', 'advertiser_id']);
                $t->index('advertiser_id');
            });
        } elseif (! Schema::hasColumn('bc_accounts', 'bc_name')) {
            Schema::table('bc_accounts', fn (Blueprint $t) => $t->text('bc_name')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['ad_recommendations', 'tiktok_audiences', 'ad_launches', 'ad_media', 'ad_clicks', 'weekly_report_settings',
            'conversion_events', 'products', 'meta_campaigns', 'meta_accounts', 'tiktok_pixels', 'tiktok_campaigns', 'tiktok_accounts'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
