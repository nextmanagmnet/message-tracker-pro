<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Wallet: one append-only ledger, a balance that can never go negative, and a provider reference (Whish
// externalId / bank reference) credited once however often the notice arrives. Money only moves via App\Modules\Wallet\Ledger.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $table) {
            $table->foreignUuid('client_id')->primary()->constrained()->cascadeOnDelete();
            $table->char('currency', 3)->default('USD');
            $table->decimal('balance', 14, 2)->default(0);
            $table->string('reference_code', 8)->unique(); // W-XXXXXX, quoted on bank transfers
            $table->timestamps();
        });

        Schema::create('wallet_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('client_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 14, 2); // + money in, - money out
            $table->decimal('balance_after', 14, 2);
            $table->enum('kind', ['topup', 'request', 'refund', 'adjustment']);
            $table->string('provider')->nullable();     // manual, whish, ...
            $table->string('provider_ref')->nullable(); // NULLs never collide, so only real references dedupe
            $table->string('note', 300)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['provider', 'provider_ref']);
            $table->index(['client_id', 'created_at']);
        });

        Schema::create('whish_payments', function (Blueprint $table) {
            $table->uuid('external_id')->primary(); // what Whish knows the payment by
            $table->foreignUuid('client_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->enum('currency', ['USD', 'LBP']);
            $table->enum('status', ['created', 'success', 'failed'])->default('created');
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->timestamp('settled_at')->nullable();
            $table->index(['status', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE wallets ADD CONSTRAINT wallets_balance_nonnegative CHECK (balance >= 0)');
            DB::statement('ALTER TABLE wallet_entries ADD CONSTRAINT wallet_entries_amount_nonzero CHECK (amount <> 0)');
            DB::statement('ALTER TABLE whish_payments ADD CONSTRAINT whish_payments_amount_positive CHECK (amount > 0)');
            // A ledger is never edited.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION wallet_entries_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN RAISE EXCEPTION 'wallet_entries is append-only'; END $$;
                CREATE TRIGGER wallet_entries_no_change BEFORE UPDATE OR DELETE ON wallet_entries
                FOR EACH ROW EXECUTE FUNCTION wallet_entries_immutable();
            SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whish_payments');
        Schema::dropIfExists('wallet_entries');
        Schema::dropIfExists('wallets');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS wallet_entries_immutable()');
        }
    }
};
