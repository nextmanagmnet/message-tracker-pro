<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Agencies and their linked users (ad-account invites). Only a hash of each invite token is stored.
// Accepting an invite also writes tiktok_accounts (owned by the TikTok module); see Core README.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_account_invites', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('agency_id')->constrained()->cascadeOnDelete();
            $table->string('advertiser_id');
            $table->string('advertiser_name')->nullable();
            $table->string('token_hash')->unique();
            $table->string('note', 200)->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('expires_at')->default(DB::raw("now() + interval '30 days'"));
            $table->timestamp('accepted_at')->nullable();
            $table->uuid('accepted_by')->nullable();
            $table->timestamp('revoked_at')->nullable();
        });
        // At most one open invite per ad account (inviting again replaces it).
        DB::statement('CREATE UNIQUE INDEX ad_account_invites_open ON ad_account_invites (agency_id, advertiser_id) WHERE accepted_at IS NULL AND revoked_at IS NULL');

        Schema::create('agency_client_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('agency_id')->constrained()->cascadeOnDelete();
            $table->string('agency_name');
            $table->foreignUuid('client_id')->constrained()->cascadeOnDelete();
            $table->string('advertiser_id');
            $table->string('advertiser_name')->nullable();
            $table->uuid('invite_id')->nullable();
            $table->foreign('invite_id')->references('id')->on('ad_account_invites')->nullOnDelete();
            $table->string('status')->default('active');
            $table->timestamp('linked_at')->useCurrent();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_by')->nullable();
            $table->boolean('can_run_ads')->default(true);
            $table->index(['agency_id', 'status']);
            $table->index(['client_id', 'status']);
        });
        DB::statement("ALTER TABLE agency_client_links ADD CONSTRAINT agency_client_links_status_chk CHECK (status IN ('active', 'revoked'))");
        DB::statement("ALTER TABLE agency_client_links ADD CONSTRAINT agency_client_links_by_chk CHECK (revoked_by IN ('user', 'agency'))");
        // An ad account is managed by one agency at a time.
        DB::statement("CREATE UNIQUE INDEX agency_client_links_active ON agency_client_links (advertiser_id) WHERE status = 'active'");
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_client_links');
        Schema::dropIfExists('ad_account_invites');
    }
};
