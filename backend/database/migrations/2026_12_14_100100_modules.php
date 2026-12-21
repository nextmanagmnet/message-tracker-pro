<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Modules (one login, several products). agency_limits (payment_controls) is created by the Money migration.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->text('description')->nullable();
            $table->integer('sort')->default(0);
            $table->boolean('active')->default(true);
        });
        Schema::create('module_plans', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('module_id');
            $table->foreign('module_id')->references('id')->on('modules')->cascadeOnDelete();
            $table->string('name');
            $table->decimal('price_usd', 10, 2)->default(0);
            $table->boolean('active')->default(true);
        });
        Schema::create('agency_modules', function (Blueprint $table) {
            $table->foreignUuid('agency_id')->constrained()->cascadeOnDelete();
            $table->string('module_id');
            $table->foreign('module_id')->references('id')->on('modules')->cascadeOnDelete();
            $table->string('plan_id')->nullable();
            $table->foreign('plan_id')->references('id')->on('module_plans')->nullOnDelete();
            $table->string('status')->default('active');
            $table->timestamp('updated_at')->useCurrent();
            $table->primary(['agency_id', 'module_id']);
        });
        DB::statement("ALTER TABLE agency_modules ADD CONSTRAINT agency_modules_status_chk CHECK (status IN ('active', 'trial', 'off'))");

        DB::table('modules')->insert([
            ['id' => 'ads', 'name' => 'TikTok Ads', 'description' => 'Campaigns, tracking, wallet and the team inbox', 'sort' => 1],
            ['id' => 'studio', 'name' => 'Studio', 'description' => 'AI social media: brand, strategy, posts, videos and UGC', 'sort' => 2],
        ]);
        // Everyone who exists keeps the product they use; new customers get it too.
        DB::statement("INSERT INTO agency_modules (agency_id, module_id) SELECT id, 'ads' FROM agencies");
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION give_default_module() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  INSERT INTO agency_modules (agency_id, module_id) VALUES (NEW.id, 'ads') ON CONFLICT DO NOTHING;
  RETURN NEW;
END $$;
SQL);
        DB::unprepared('DROP TRIGGER IF EXISTS agencies_default_module ON agencies');
        DB::unprepared('CREATE TRIGGER agencies_default_module AFTER INSERT ON agencies FOR EACH ROW EXECUTE FUNCTION give_default_module()');
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS agencies_default_module ON agencies');
        DB::unprepared('DROP FUNCTION IF EXISTS give_default_module()');
        Schema::dropIfExists('agency_modules');
        Schema::dropIfExists('module_plans');
        Schema::dropIfExists('modules');
    }
};
