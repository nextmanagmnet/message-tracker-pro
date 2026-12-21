<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Ads module, part 1: columns the ads features add to shared tables (agencies, clients) + DB-enforced
// Individual-account limits (wob_foundation), order markers (order_marker_and_catalog, default_order_value,
// growth_features purchase trigger). Everything is guarded so another module creating the same column first is fine.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('agencies', 'account_type')) {
            Schema::table('agencies', fn (Blueprint $t) => $t->string('account_type')->default('agency'));
            DB::statement("ALTER TABLE agencies ADD CONSTRAINT agencies_account_type_chk CHECK (account_type IN ('individual','agency'))");
        }

        $cols = [
            'order_marker' => "TEXT NOT NULL DEFAULT 'ORDER CONFIRMED'",
            'default_order_value' => 'NUMERIC CHECK (default_order_value > 0 AND default_order_value < 1000000000)',
            'default_order_currency' => "TEXT CHECK (default_order_currency ~ '^[A-Z]{3}$')",
            'purchase_trigger' => "TEXT NOT NULL DEFAULT 'confirmation' CHECK (purchase_trigger IN ('confirmation','delivery'))",
            'delivery_marker' => "TEXT NOT NULL DEFAULT 'ORDER DELIVERED'",
            'return_marker' => "TEXT NOT NULL DEFAULT 'ORDER RETURNED'",
        ];
        foreach ($cols as $name => $def) {
            if (! Schema::hasColumn('clients', $name)) {
                DB::statement("ALTER TABLE clients ADD COLUMN {$name} {$def}");
            }
        }

        // Errors start with 'WOB_LIMIT:' so controllers can turn them into a friendly 409.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION wob_enforce_individual_limits() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE _agency uuid; _type text; _count int;
BEGIN
  IF TG_TABLE_NAME IN ('clients', 'agency_members') THEN _agency := NEW.agency_id;
  ELSE SELECT c.agency_id INTO _agency FROM clients c WHERE c.id = NEW.client_id; END IF;
  IF _agency IS NULL THEN RETURN NEW; END IF;
  SELECT a.account_type INTO _type FROM agencies a WHERE a.id = _agency;
  IF _type IS DISTINCT FROM 'individual' THEN RETURN NEW; END IF;

  IF TG_TABLE_NAME = 'clients' THEN
    SELECT count(*) INTO _count FROM clients WHERE agency_id = _agency AND id <> NEW.id;
    IF _count >= 1 THEN RAISE EXCEPTION 'WOB_LIMIT: client' USING HINT = 'Individual accounts can have only one business.'; END IF;
  ELSIF TG_TABLE_NAME = 'agency_members' THEN
    SELECT count(*) INTO _count FROM agency_members WHERE agency_id = _agency AND id <> NEW.id;
    IF _count >= 1 THEN RAISE EXCEPTION 'WOB_LIMIT: member' USING HINT = 'Individual accounts cannot invite team members.'; END IF;
  ELSIF TG_TABLE_NAME = 'tiktok_accounts' THEN
    SELECT count(*) INTO _count FROM tiktok_accounts t JOIN clients c ON c.id = t.client_id
      WHERE c.agency_id = _agency AND t.id <> NEW.id AND t.advertiser_id <> NEW.advertiser_id;
    IF _count >= 1 THEN RAISE EXCEPTION 'WOB_LIMIT: tiktok' USING HINT = 'Individual accounts can connect only one TikTok ad account.'; END IF;
  END IF;
  RETURN NEW;
END $$;
SQL);
        // ponytail: the whatsapp_numbers limit trigger belongs with that table (Inbox module); meta needs none (UNIQUE client_id).
        DB::unprepared('DROP TRIGGER IF EXISTS wob_limits_clients ON clients');
        DB::unprepared('CREATE TRIGGER wob_limits_clients BEFORE INSERT OR UPDATE OF agency_id ON clients FOR EACH ROW EXECUTE FUNCTION wob_enforce_individual_limits()');
        DB::unprepared('DROP TRIGGER IF EXISTS wob_limits_agency_members ON agency_members');
        DB::unprepared('CREATE TRIGGER wob_limits_agency_members BEFORE INSERT OR UPDATE OF agency_id ON agency_members FOR EACH ROW EXECUTE FUNCTION wob_enforce_individual_limits()');
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS wob_limits_clients ON clients');
        DB::unprepared('DROP TRIGGER IF EXISTS wob_limits_agency_members ON agency_members');
        DB::unprepared('DROP TRIGGER IF EXISTS wob_limits_tiktok_accounts ON tiktok_accounts');
        DB::unprepared('DROP FUNCTION IF EXISTS wob_enforce_individual_limits()');
    }
};
