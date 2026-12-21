<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Core tables ported from Supabase: profiles, account types, team permissions, client logins, invites,
// platform admins. RLS is gone; Core\Access enforces the same rules in code.
// The individual-account plan limits (WOB_LIMIT triggers) live in the ads migration ads_core_columns_and_limits.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_sign_in_at')->nullable();
            $table->boolean('needs_password')->default(false); // invited user who has not chosen a password yet
        });

        Schema::create('profiles', function (Blueprint $table) {
            $table->foreignUuid('id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('email');
            $table->string('full_name')->nullable();
            $table->text('avatar_url')->nullable();
            $table->timestamps();
        });

        Schema::table('agencies', function (Blueprint $table) {
            $table->string('account_type')->default('agency');
        });
        DB::statement("ALTER TABLE agencies ADD CONSTRAINT agencies_account_type_chk CHECK (account_type IN ('individual', 'agency'))");

        // permissions: null = every permission (admins from before permissions existed); Supabase had text[].
        Schema::table('agency_members', function (Blueprint $table) {
            $table->jsonb('permissions')->nullable();
        });
        DB::statement("ALTER TABLE agency_members ADD CONSTRAINT agency_members_permissions_chk CHECK (permissions IS NULL OR (jsonb_typeof(permissions) = 'array' AND permissions <@ '[\"clients\",\"funding\",\"ad_accounts\",\"campaigns\"]'::jsonb))");
        DB::statement("ALTER TABLE agency_members ADD CONSTRAINT agency_members_client_role_chk CHECK ((role = 'client') = (client_id IS NOT NULL))");

        Schema::create('team_invites', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('agency_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('role');
            $table->jsonb('permissions')->default('[]');
            $table->uuid('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('accepted_at')->nullable();
            $table->uuid('accepted_by')->nullable();
            $table->index('agency_id');
        });
        DB::statement("ALTER TABLE team_invites ADD CONSTRAINT team_invites_role_chk CHECK (role IN ('admin', 'viewer'))");
        DB::statement("ALTER TABLE team_invites ADD CONSTRAINT team_invites_permissions_chk CHECK (jsonb_typeof(permissions) = 'array' AND permissions <@ '[\"clients\",\"funding\",\"ad_accounts\",\"campaigns\"]'::jsonb)");
        DB::statement('CREATE UNIQUE INDEX team_invites_pending_email ON team_invites (lower(email)) WHERE accepted_at IS NULL');

        Schema::create('client_invites', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('agency_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('client_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->uuid('created_by')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('accepted_at')->nullable();
            $table->uuid('accepted_by')->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX client_invites_pending_email ON client_invites (lower(email)) WHERE accepted_at IS NULL');

        Schema::create('platform_admins', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_admins');
        Schema::dropIfExists('client_invites');
        Schema::dropIfExists('team_invites');
        DB::statement('ALTER TABLE agency_members DROP CONSTRAINT IF EXISTS agency_members_client_role_chk, DROP CONSTRAINT IF EXISTS agency_members_permissions_chk');
        Schema::table('agency_members', fn (Blueprint $t) => $t->dropColumn('permissions'));
        Schema::table('agencies', fn (Blueprint $t) => $t->dropColumn('account_type'));
        Schema::dropIfExists('profiles');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['last_sign_in_at', 'needs_password']));
    }
};
