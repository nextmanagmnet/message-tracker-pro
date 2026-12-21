<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Manual wallet payments, owner limits, top-up requests and TikTok Business Center funding. Same table and column
// names as Supabase. Every rule that guards money is a CHECK / unique index here, not only PHP.
// Timestamps are timestamptz with DB defaults (models set $timestamps = false), so "last 24 hours" is exact.
return new class extends Migration
{
    public function up(): void
    {
        $id = fn (Blueprint $t) => $t->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));

        Schema::create('agency_limits', function (Blueprint $t) {
            $t->foreignUuid('agency_id')->primary()->constrained()->cascadeOnDelete();
            $t->decimal('max_daily_transfer', 14, 2)->default(5000);   // leaving the Business Center per rolling 24h
            $t->decimal('payment_approval_over', 14, 2)->default(500); // manual payment above this needs the owner
            $t->decimal('payment_daily_cap', 14, 2)->default(10000);   // manual payments per rolling 24h
            $t->uuid('updated_by')->nullable();
            $t->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('agency_wallet_settings', function (Blueprint $t) {
            $t->foreignUuid('agency_id')->primary()->constrained()->cascadeOnDelete();
            $t->decimal('commission_percent', 5, 2)->default(0);
            $t->decimal('flat_fee', 10, 2)->default(0);
            $t->decimal('min_topup', 10, 2)->default(10);
            $t->text('payment_instructions')->nullable();
            $t->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('bc_connections', function (Blueprint $t) use ($id) {
            $id($t);
            $t->foreignUuid('agency_id')->unique()->constrained()->cascadeOnDelete();
            $t->text('bc_id')->nullable();
            $t->text('bc_name')->nullable();
            $t->text('access_token'); // encrypted cast
            $t->text('refresh_token')->nullable(); // encrypted cast
            $t->timestampTz('token_expires_at')->nullable();
            $t->decimal('max_transfer', 14, 2)->default(1000); // cap per single top-up
            $t->uuid('connected_by')->nullable();
            $t->timestampTz('connected_at')->useCurrent();
            $t->jsonb('selected_bc_ids')->nullable(); // null = all; [] = must choose first (Supabase: text[])
        });

        Schema::create('fund_transfers', function (Blueprint $t) use ($id) {
            $id($t);
            $t->foreignUuid('agency_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('client_id')->nullable()->constrained()->nullOnDelete();
            $t->text('advertiser_id');
            $t->text('advertiser_name')->nullable();
            $t->decimal('amount', 14, 2);
            $t->string('type')->default('RECHARGE');
            $t->uuid('request_id')->unique()->default(DB::raw('gen_random_uuid()')); // sent to TikTok: a repeat can't double-fund
            $t->string('status')->default('pending');
            $t->jsonb('response')->nullable();
            $t->uuid('created_by')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->text('bc_id')->nullable();
            $t->text('bc_name')->nullable();
            $t->index(['agency_id', 'created_at']);
        });

        Schema::create('bc_accounts', function (Blueprint $t) {
            $t->foreignUuid('agency_id')->constrained()->cascadeOnDelete();
            $t->text('bc_id');
            $t->text('bc_name')->nullable();
            $t->text('advertiser_id');
            $t->text('advertiser_name')->nullable();
            $t->timestampTz('updated_at')->useCurrent();
            $t->unique(['agency_id', 'advertiser_id']);
            $t->index('advertiser_id');
        });

        Schema::create('topup_requests', function (Blueprint $t) use ($id) {
            $id($t);
            $t->foreignUuid('client_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('funding_agency_id')->constrained('agencies')->cascadeOnDelete();
            $t->text('advertiser_id');
            $t->text('advertiser_name')->nullable();
            $t->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->decimal('amount', 12, 2);
            $t->char('currency', 3)->default('USD');
            $t->string('note', 300)->nullable();
            $t->string('status')->default('pending');
            $t->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampTz('decided_at')->nullable();
            $t->foreignUuid('fund_transfer_id')->nullable()->constrained('fund_transfers')->nullOnDelete();
            $t->text('error')->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->decimal('fee', 12, 2)->default(0);
            $t->foreignUuid('wallet_entry_id')->nullable()->constrained('wallet_entries')->nullOnDelete();
            $t->foreignUuid('refund_entry_id')->nullable()->constrained('wallet_entries')->nullOnDelete();
            $t->text('client_name')->nullable();
            $t->index(['funding_agency_id', 'status', 'created_at']);
            $t->index(['client_id', 'created_at']);
        });

        Schema::create('wallet_payments', function (Blueprint $t) use ($id) {
            $id($t);
            $t->foreignUuid('agency_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('client_id')->constrained()->cascadeOnDelete();
            $t->text('client_name')->nullable();
            $t->decimal('amount', 14, 2);
            $t->char('currency', 3)->default('USD');
            $t->string('reference', 100); // the bank reference, or the form's one-time key
            $t->string('note', 300)->nullable();
            $t->string('status')->default('approved');
            $t->uuid('recorded_by');
            $t->uuid('decided_by')->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->foreignUuid('entry_id')->nullable()->constrained('wallet_entries')->nullOnDelete();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['agency_id', 'created_at']);
        });

        // The ledger row that a request produced. No FK: wallet_entries is append-only, a FK action would be an UPDATE.
        Schema::table('wallet_entries', function (Blueprint $t) {
            $t->uuid('request_id')->nullable()->index();
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach ([
            'agency_limits ADD CONSTRAINT agency_limits_positive CHECK (max_daily_transfer > 0 AND payment_approval_over >= 0 AND payment_daily_cap > 0)',
            'agency_wallet_settings ADD CONSTRAINT agency_wallet_settings_ok CHECK (commission_percent BETWEEN 0 AND 50 AND flat_fee >= 0 AND min_topup > 0 AND char_length(payment_instructions) <= 1000)',
            'bc_connections ADD CONSTRAINT bc_connections_max_positive CHECK (max_transfer > 0)',
            'fund_transfers ADD CONSTRAINT fund_transfers_amount_positive CHECK (amount > 0)',
            "fund_transfers ADD CONSTRAINT fund_transfers_type_ok CHECK (type IN ('RECHARGE', 'REFUND'))",
            "fund_transfers ADD CONSTRAINT fund_transfers_status_ok CHECK (status IN ('pending', 'sent', 'failed', 'unknown'))",
            'topup_requests ADD CONSTRAINT topup_requests_amount_ok CHECK (amount > 0 AND amount <= 100000 AND fee >= 0)',
            "topup_requests ADD CONSTRAINT topup_requests_status_ok CHECK (status IN ('pending', 'approving', 'approved', 'declined', 'cancelled', 'failed'))",
            'wallet_payments ADD CONSTRAINT wallet_payments_amount_positive CHECK (amount > 0)',
            "wallet_payments ADD CONSTRAINT wallet_payments_status_ok CHECK (status IN ('pending', 'approved', 'rejected'))",
            // an approved payment always says who decided it
            "wallet_payments ADD CONSTRAINT wallet_payments_decided CHECK (status = 'pending' OR decided_by IS NOT NULL)",
        ] as $sql) {
            DB::statement("ALTER TABLE $sql");
        }
        // 'approving' = the transfer is being sent: no second request can open for that ad account.
        DB::statement("CREATE UNIQUE INDEX topup_requests_one_pending ON topup_requests (advertiser_id) WHERE status IN ('pending', 'approving')");
        // A bank reference counts once, whoever records it.
        DB::statement("CREATE UNIQUE INDEX wallet_payments_reference_once ON wallet_payments (reference) WHERE status <> 'rejected'");
    }

    public function down(): void
    {
        Schema::table('wallet_entries', fn (Blueprint $t) => $t->dropColumn('request_id'));
        foreach (['wallet_payments', 'topup_requests', 'bc_accounts', 'fund_transfers', 'bc_connections', 'agency_wallet_settings', 'agency_limits'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
