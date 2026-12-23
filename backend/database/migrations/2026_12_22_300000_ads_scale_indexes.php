<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Already present from the create migration (not repeated): tiktok_accounts(client_id), meta_accounts(client_id unique), ad_clicks(created_at),
// conversion_events retry partial index, ad_recommendations(client_id, status, created_at).
// Indexes for the hot Ads queries at ~1000 agencies: per-client reads, the 15-minute fan-out, retries, and chunked retention.
// IF NOT EXISTS + hasTable/hasColumn guards: safe to rerun and when another module owns the table.
return new class extends Migration
{
    private const INDEXES = [
        // [table, name, definition, required column]
        ['tiktok_campaigns', 'ads_tt_campaigns_client_spend_idx', '(client_id, spend DESC)', 'client_id'],
        ['tiktok_campaigns', 'ads_tt_campaigns_account_idx', '(tiktok_account_id)', 'tiktok_account_id'],
        ['meta_campaigns', 'ads_meta_campaigns_client_spend_idx', '(client_id, spend DESC)', 'client_id'],
        ['meta_campaigns', 'ads_meta_campaigns_account_idx', '(meta_account_id)', 'meta_account_id'],
        ['tiktok_accounts', 'ads_tt_accounts_expiry_idx', '(token_expires_at)', 'token_expires_at'],
        ['tiktok_accounts', 'ads_tt_accounts_managed_idx', '(managed_by_agency_id) WHERE managed_by_agency_id IS NOT NULL', 'managed_by_agency_id'],
        ['conversion_events', 'ads_conv_client_created_idx', '(client_id, created_at DESC)', 'client_id'],
        ['conversion_events', 'ads_conv_client_sent_idx', '(client_id, sent_at) WHERE status = \'sent\'', 'sent_at'],
        ['ad_clicks', 'ads_clicks_ttclid_idx', '(ttclid) WHERE ttclid IS NOT NULL', 'ttclid'],
        ['integration_jobs', 'ads_jobs_created_idx', '(created_at)', 'created_at'],
        ['integration_jobs', 'ads_jobs_agency_started_idx', '(agency_id, started_at DESC)', 'agency_id'],
        ['integration_jobs', 'ads_jobs_client_started_idx', '(client_id, started_at DESC)', 'client_id'],
        ['tiktok_audiences', 'ads_audiences_client_idx', '(client_id, created_at)', 'client_id'],
        ['tiktok_audiences', 'ads_audiences_refresh_idx', '(status) WHERE tiktok_audience_id IS NOT NULL', 'tiktok_audience_id'],
        ['weekly_report_settings', 'ads_weekly_enabled_idx', '(client_id) WHERE enabled', 'enabled'],
        ['ad_launches', 'ads_launches_client_idx', '(client_id, created_at DESC)', 'client_id'],
        ['ad_media', 'ads_media_client_idx', '(client_id, created_at DESC)', 'client_id'],
        ['products', 'ads_products_client_idx', '(client_id, created_at DESC)', 'client_id'],
        ['leads', 'ads_leads_client_created_idx', '(client_id, created_at DESC)', 'client_id'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $name, $def, $col]) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $col)) {
                DB::statement("CREATE INDEX IF NOT EXISTS {$name} ON {$table} {$def}");
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [, $name]) {
            DB::statement("DROP INDEX IF EXISTS {$name}");
        }
    }
};
