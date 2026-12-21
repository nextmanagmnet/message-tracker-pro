<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Studio (all studio_* Supabase migrations, same table and column names). Differences from Supabase:
//  - no RLS/grants/storage policies: App\Modules\Studio authorizes in code; files live on a Laravel disk.
//  - uuid[] columns (hashtags, asset_ids, reference_asset_ids) are jsonb arrays (import with to_jsonb()).
//  - module_plans gets the monthly_credits column (core owns module_plans/agency_modules).
// Money-like rules stay in the database: append-only credit ledger, one reserve and one refund per job,
// refund = exactly the reserved amount of a failed job, balance can never go below zero (advisory lock per agency).
return new class extends Migration
{
    public function up(): void
    {
        $this->down(); // replace-safe: migrate:fresh drops tables but not functions/columns of other tables
        DB::unprepared(<<<'SQL'
        CREATE OR REPLACE FUNCTION studio_touch_updated_at() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN NEW.updated_at := now(); RETURN NEW; END $$;

        CREATE TABLE studio_brands (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          name text NOT NULL CHECK (char_length(name) BETWEEN 1 AND 200),
          logo_path text,
          colors jsonb NOT NULL DEFAULT '[]',
          fonts jsonb NOT NULL DEFAULT '[]',
          tone text CHECK (char_length(tone) <= 2000),
          guideline_path text,
          notes text CHECK (char_length(notes) <= 5000),
          status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'ready')),
          created_at timestamptz NOT NULL DEFAULT now(),
          updated_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE INDEX studio_brands_agency_idx ON studio_brands (agency_id);
        CREATE TRIGGER studio_brands_touch BEFORE UPDATE ON studio_brands FOR EACH ROW EXECUTE FUNCTION studio_touch_updated_at();

        CREATE TABLE studio_strategies (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          brand_id uuid REFERENCES studio_brands(id) ON DELETE CASCADE,
          content jsonb NOT NULL DEFAULT '{}',
          created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE INDEX studio_strategies_agency_idx ON studio_strategies (agency_id, created_at DESC);

        CREATE TABLE studio_jobs (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          kind text NOT NULL CHECK (kind IN ('strategy', 'image', 'carousel', 'video', 'ugc')),
          status text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'running', 'done', 'failed')),
          quality text NOT NULL CHECK (quality IN ('fast', 'best')),
          input jsonb NOT NULL DEFAULT '{}',
          output jsonb,
          error text,
          credits_reserved int NOT NULL DEFAULT 0 CHECK (credits_reserved >= 0),
          created_by uuid,
          created_at timestamptz NOT NULL DEFAULT now(),
          finished_at timestamptz
        );
        CREATE INDEX studio_jobs_agency_idx ON studio_jobs (agency_id, created_at DESC);
        CREATE INDEX studio_jobs_queue_idx ON studio_jobs (status, created_at) WHERE status IN ('queued', 'running');

        CREATE TABLE studio_assets (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          job_id uuid REFERENCES studio_jobs(id) ON DELETE SET NULL,
          kind text NOT NULL,
          storage_path text NOT NULL,
          meta jsonb NOT NULL DEFAULT '{}',
          approved boolean NOT NULL DEFAULT false,
          created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE INDEX studio_assets_agency_idx ON studio_assets (agency_id, created_at DESC);
        CREATE INDEX studio_assets_job_idx ON studio_assets (job_id);

        -- Credit ledger: append-only, balance = sum(delta).
        CREATE TABLE studio_credit_entries (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          delta int NOT NULL CHECK (delta <> 0),
          reason text NOT NULL CHECK (reason IN ('plan_grant', 'purchase', 'reserve', 'refund', 'adjustment')),
          job_id uuid REFERENCES studio_jobs(id) ON DELETE SET NULL,
          note text CHECK (char_length(note) <= 500),
          created_at timestamptz NOT NULL DEFAULT now(),
          CHECK ((reason = 'reserve' AND delta < 0) OR (reason = 'refund' AND delta > 0) OR reason NOT IN ('reserve', 'refund'))
        );
        CREATE INDEX studio_credit_entries_agency_idx ON studio_credit_entries (agency_id, created_at DESC);
        CREATE UNIQUE INDEX studio_credit_entries_one_reserve ON studio_credit_entries (job_id) WHERE reason = 'reserve' AND job_id IS NOT NULL;
        CREATE UNIQUE INDEX studio_credit_entries_one_refund ON studio_credit_entries (job_id) WHERE reason = 'refund' AND job_id IS NOT NULL;

        CREATE OR REPLACE FUNCTION studio_credit_entries_immutable() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'studio_credit_entries is append-only'; END $$;
        CREATE TRIGGER studio_credit_entries_no_change BEFORE UPDATE OR DELETE ON studio_credit_entries
        FOR EACH ROW EXECUTE FUNCTION studio_credit_entries_immutable();

        -- Last line of defence whatever code inserts: no overdraft, and a refund is exactly the reserve of a failed job.
        CREATE OR REPLACE FUNCTION studio_credit_entries_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
          PERFORM pg_advisory_xact_lock(hashtextextended('studio_credits:' || NEW.agency_id::text, 0));
          IF NEW.delta < 0 AND COALESCE((SELECT sum(delta) FROM studio_credit_entries WHERE agency_id = NEW.agency_id), 0) + NEW.delta < 0 THEN
            RAISE EXCEPTION 'STUDIO_NO_CREDITS';
          END IF;
          IF NEW.reason = 'refund' AND NOT EXISTS (
            SELECT 1 FROM studio_credit_entries e JOIN studio_jobs j ON j.id = e.job_id
            WHERE e.job_id = NEW.job_id AND e.reason = 'reserve' AND e.agency_id = NEW.agency_id AND e.delta = -NEW.delta AND j.status = 'failed'
          ) THEN RAISE EXCEPTION 'STUDIO_BAD_REFUND'; END IF;
          RETURN NEW;
        END $$;
        CREATE TRIGGER studio_credit_entries_guard BEFORE INSERT ON studio_credit_entries
        FOR EACH ROW EXECUTE FUNCTION studio_credit_entries_guard();

        CREATE TABLE studio_credit_costs (
          kind text NOT NULL CHECK (kind IN ('strategy', 'image', 'carousel', 'video', 'ugc')),
          quality text NOT NULL CHECK (quality IN ('fast', 'best')),
          credits int NOT NULL CHECK (credits > 0),
          PRIMARY KEY (kind, quality)
        );
        INSERT INTO studio_credit_costs (kind, quality, credits) VALUES  -- PROVISIONAL prices, edit rows without a migration
          ('strategy', 'fast', 5), ('strategy', 'best', 10), ('image', 'fast', 2), ('image', 'best', 5),
          ('carousel', 'fast', 8), ('carousel', 'best', 20), ('video', 'fast', 30), ('video', 'best', 80),
          ('ugc', 'fast', 40), ('ugc', 'best', 100);

        CREATE TABLE studio_limits (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid UNIQUE REFERENCES agencies(id) ON DELETE CASCADE,
          daily_credit_cap int NOT NULL CHECK (daily_credit_cap >= 0)
        );
        CREATE UNIQUE INDEX studio_limits_one_default ON studio_limits ((true)) WHERE agency_id IS NULL;
        INSERT INTO studio_limits (agency_id, daily_credit_cap) VALUES (NULL, 200);

        -- module_plans (core migration) carries the monthly credits of a Studio plan; 0 = none included.
        ALTER TABLE module_plans ADD COLUMN monthly_credits int NOT NULL DEFAULT 0 CHECK (monthly_credits >= 0);

        CREATE TABLE studio_plan_grants (
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          period date NOT NULL CHECK (period = date_trunc('month', period)::date),
          plan_id text REFERENCES module_plans(id) ON DELETE SET NULL,
          credits int NOT NULL CHECK (credits > 0),
          granted_at timestamptz NOT NULL DEFAULT now(),
          PRIMARY KEY (agency_id, period)
        );

        CREATE TABLE studio_posts (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          brand_id uuid NOT NULL REFERENCES studio_brands(id) ON DELETE CASCADE,
          strategy_id uuid REFERENCES studio_strategies(id) ON DELETE SET NULL,
          week_start date NOT NULL,
          scheduled_for timestamptz,
          format text NOT NULL CHECK (format IN ('image', 'carousel', 'video', 'ugc', 'story')),
          title text NOT NULL DEFAULT '' CHECK (char_length(title) <= 300),
          caption text NOT NULL DEFAULT '' CHECK (char_length(caption) <= 5000),
          hashtags jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(hashtags) = 'array'),
          headline text NOT NULL DEFAULT '' CHECK (char_length(headline) <= 300),
          cta text NOT NULL DEFAULT '' CHECK (char_length(cta) <= 300),
          prompt text NOT NULL DEFAULT '' CHECK (char_length(prompt) <= 3000),
          status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'in_review', 'approved', 'skipped', 'scheduled', 'posted', 'failed')),
          asset_ids jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(asset_ids) = 'array' AND jsonb_array_length(asset_ids) <= 10),
          platform text CHECK (platform IN ('instagram', 'facebook', 'tiktok')),
          external_post_id text,
          ai_generated boolean NOT NULL DEFAULT true,
          created_at timestamptz NOT NULL DEFAULT now(),
          updated_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE INDEX studio_posts_agency_week_idx ON studio_posts (agency_id, week_start);
        CREATE INDEX studio_posts_brand_week_idx ON studio_posts (brand_id, week_start);
        CREATE TRIGGER studio_posts_touch BEFORE UPDATE ON studio_posts FOR EACH ROW EXECUTE FUNCTION studio_touch_updated_at();

        CREATE TABLE studio_post_events (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          post_id uuid NOT NULL REFERENCES studio_posts(id) ON DELETE CASCADE,
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          from_status text,
          to_status text NOT NULL,
          note text CHECK (char_length(note) <= 1000),
          actor uuid,
          created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE INDEX studio_post_events_post_idx ON studio_post_events (post_id, created_at);
        -- Append-only: UPDATE never; DELETE only as a cascade from the post/agency (trigger depth >= 2).
        CREATE OR REPLACE FUNCTION studio_post_events_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
          IF TG_OP = 'UPDATE' OR pg_trigger_depth() < 2 THEN RAISE EXCEPTION 'studio_post_events is append-only'; END IF;
          RETURN OLD;
        END $$;
        CREATE TRIGGER studio_post_events_guard BEFORE UPDATE OR DELETE ON studio_post_events FOR EACH ROW EXECUTE FUNCTION studio_post_events_guard();

        CREATE TABLE studio_social_accounts (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          platform text NOT NULL CHECK (platform IN ('instagram', 'facebook', 'tiktok')),
          external_id text NOT NULL,
          display_name text,
          avatar_url text,
          token_encrypted text, -- Laravel 'encrypted' cast; never returned by the API
          status text NOT NULL DEFAULT 'connected' CHECK (status IN ('connected', 'needs_reconnect', 'pending_approval', 'revoked')),
          connected_at timestamptz NOT NULL DEFAULT now(),
          last_checked_at timestamptz,
          UNIQUE (agency_id, platform, external_id)
        );

        CREATE TABLE studio_provider_costs (
          kind text NOT NULL CHECK (kind IN ('strategy', 'image', 'carousel', 'video', 'ugc')),
          quality text NOT NULL CHECK (quality IN ('fast', 'best')),
          provider text NOT NULL CHECK (char_length(provider) BETWEEN 1 AND 100),
          unit text NOT NULL CHECK (char_length(unit) BETWEEN 1 AND 50),
          unit_cost_usd numeric(12,6) NOT NULL CHECK (unit_cost_usd >= 0),
          updated_at timestamptz NOT NULL DEFAULT now(),
          PRIMARY KEY (kind, quality, provider)
        );
        CREATE TABLE studio_job_costs (
          job_id uuid PRIMARY KEY REFERENCES studio_jobs(id) ON DELETE CASCADE,
          provider text NOT NULL,
          units numeric NOT NULL CHECK (units >= 0),
          cost_usd numeric(12,6) NOT NULL CHECK (cost_usd >= 0),
          recorded_at timestamptz NOT NULL DEFAULT now()
        );

        CREATE TABLE studio_settings (
          agency_id uuid PRIMARY KEY REFERENCES agencies(id) ON DELETE CASCADE,
          reviewed boolean NOT NULL DEFAULT false,
          review_sample_pct int NOT NULL DEFAULT 10 CHECK (review_sample_pct BETWEEN 0 AND 100)
        );
        CREATE TABLE studio_reviews (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          post_id uuid NOT NULL REFERENCES studio_posts(id) ON DELETE CASCADE,
          status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'changes_requested')),
          note text CHECK (char_length(note) <= 2000),
          reviewer uuid,
          created_at timestamptz NOT NULL DEFAULT now(),
          decided_at timestamptz
        );
        CREATE INDEX studio_reviews_queue_idx ON studio_reviews (created_at) WHERE status = 'pending';
        CREATE INDEX studio_reviews_agency_idx ON studio_reviews (agency_id, created_at DESC);
        CREATE UNIQUE INDEX studio_reviews_one_pending ON studio_reviews (post_id) WHERE status = 'pending';
        CREATE TABLE studio_review_audit (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          review_id uuid NOT NULL REFERENCES studio_reviews(id) ON DELETE CASCADE,
          agency_id uuid NOT NULL,
          post_id uuid NOT NULL,
          actor uuid,
          action text NOT NULL CHECK (action IN ('queued', 'approved', 'changes_requested')),
          note text,
          created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE OR REPLACE FUNCTION studio_review_audit_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
          IF TG_OP = 'DELETE' AND pg_trigger_depth() >= 2 THEN RETURN OLD; END IF;
          RAISE EXCEPTION 'studio_review_audit is append-only';
        END $$;
        CREATE TRIGGER studio_review_audit_no_change BEFORE UPDATE OR DELETE ON studio_review_audit FOR EACH ROW EXECUTE FUNCTION studio_review_audit_immutable();

        CREATE TABLE studio_consents (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          subject_name text NOT NULL CHECK (char_length(btrim(subject_name)) BETWEEN 1 AND 200),
          relation text NOT NULL CHECK (relation IN ('owner', 'employee', 'model', 'customer')),
          reference_asset_ids jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(reference_asset_ids) = 'array' AND jsonb_array_length(reference_asset_ids) <= 10),
          consent_text_version text NOT NULL CHECK (char_length(consent_text_version) BETWEEN 1 AND 100),
          signed_at timestamptz NOT NULL DEFAULT now(),
          signed_by uuid NOT NULL,
          revoked_at timestamptz,
          created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE INDEX studio_consents_agency_idx ON studio_consents (agency_id, created_at DESC);
        CREATE TABLE studio_characters (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          name text NOT NULL CHECK (char_length(btrim(name)) BETWEEN 1 AND 200),
          consent_id uuid NOT NULL REFERENCES studio_consents(id) ON DELETE RESTRICT,
          reference_asset_ids jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(reference_asset_ids) = 'array' AND jsonb_array_length(reference_asset_ids) <= 10),
          created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE INDEX studio_characters_agency_idx ON studio_characters (agency_id, created_at DESC);
        CREATE OR REPLACE FUNCTION studio_characters_check_consent() RETURNS trigger LANGUAGE plpgsql AS $$
        DECLARE v_ok boolean;
        BEGIN
          SELECT true INTO v_ok FROM studio_consents c WHERE c.id = NEW.consent_id AND c.agency_id = NEW.agency_id AND c.revoked_at IS NULL;
          IF v_ok IS NOT TRUE THEN RAISE EXCEPTION 'STUDIO_CONSENT_REQUIRED'; END IF;
          RETURN NEW;
        END $$;
        CREATE TRIGGER studio_characters_consent BEFORE INSERT OR UPDATE OF consent_id, agency_id ON studio_characters
        FOR EACH ROW EXECUTE FUNCTION studio_characters_check_consent();
        CREATE OR REPLACE FUNCTION studio_consents_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
          IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'studio_consents cannot be deleted'; END IF;
          IF (NEW.id, NEW.agency_id, NEW.subject_name, NEW.relation, NEW.reference_asset_ids, NEW.consent_text_version, NEW.signed_at, NEW.signed_by)
             IS DISTINCT FROM
             (OLD.id, OLD.agency_id, OLD.subject_name, OLD.relation, OLD.reference_asset_ids, OLD.consent_text_version, OLD.signed_at, OLD.signed_by)
             OR (OLD.revoked_at IS NOT NULL AND NEW.revoked_at IS DISTINCT FROM OLD.revoked_at) THEN
            RAISE EXCEPTION 'studio_consents is append-only except revocation';
          END IF;
          RETURN NEW;
        END $$;
        CREATE TRIGGER studio_consents_guard BEFORE UPDATE OR DELETE ON studio_consents FOR EACH ROW EXECUTE FUNCTION studio_consents_guard();

        CREATE TABLE studio_post_metrics (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          post_id uuid NOT NULL REFERENCES studio_posts(id) ON DELETE CASCADE,
          captured_at timestamptz NOT NULL DEFAULT now(),
          views int CHECK (views >= 0), reach int CHECK (reach >= 0), likes int CHECK (likes >= 0),
          comments int CHECK (comments >= 0), saves int CHECK (saves >= 0), shares int CHECK (shares >= 0),
          chats int CHECK (chats >= 0), orders int CHECK (orders >= 0),
          source text NOT NULL DEFAULT 'manual' CHECK (source IN ('manual', 'import', 'api'))
        );
        CREATE INDEX studio_post_metrics_post_idx ON studio_post_metrics (post_id, captured_at DESC);
        CREATE TABLE studio_insights (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          brand_id uuid REFERENCES studio_brands(id) ON DELETE CASCADE,
          computed_at timestamptz NOT NULL DEFAULT now(),
          traits jsonb NOT NULL DEFAULT '{}',
          summary jsonb NOT NULL DEFAULT '{}'
        );
        CREATE INDEX studio_insights_brand_idx ON studio_insights (brand_id, computed_at DESC);

        CREATE TABLE studio_promotions (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          post_id uuid NOT NULL REFERENCES studio_posts(id) ON DELETE CASCADE,
          platform text NOT NULL CHECK (platform IN ('tiktok', 'meta')),
          daily_budget_usd numeric(10,2) NOT NULL CHECK (daily_budget_usd > 0 AND daily_budget_usd <= 1000),
          days int NOT NULL CHECK (days BETWEEN 1 AND 90),
          objective text NOT NULL CHECK (objective IN ('messages', 'traffic', 'awareness')),
          audience jsonb NOT NULL DEFAULT '{}',
          status text NOT NULL DEFAULT 'requested' CHECK (status IN ('requested', 'approved', 'launching', 'launched', 'failed', 'cancelled')),
          requested_by uuid,
          note text CHECK (char_length(note) <= 1000),
          created_at timestamptz NOT NULL DEFAULT now(),
          launch_id uuid,
          external_campaign_id text,
          error text CHECK (char_length(error) <= 1000),
          launched_at timestamptz
        );
        CREATE INDEX studio_promotions_agency_idx ON studio_promotions (agency_id, created_at DESC);
        CREATE INDEX studio_promotions_post_idx ON studio_promotions (post_id);

        CREATE TABLE studio_whatsapp_batches (
          id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          week_start date NOT NULL,
          phone_e164 text NOT NULL CHECK (phone_e164 ~ '^\+[1-9][0-9]{7,14}$'),
          status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'sent', 'replied', 'expired')),
          items jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(items) = 'array'),
          sent_at timestamptz,
          replied_at timestamptz,
          created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE INDEX studio_whatsapp_batches_agency_idx ON studio_whatsapp_batches (agency_id, week_start);
        CREATE INDEX studio_whatsapp_batches_phone_idx ON studio_whatsapp_batches (phone_e164, sent_at DESC);
        CREATE TABLE studio_whatsapp_opt_ins (
          agency_id uuid NOT NULL REFERENCES agencies(id) ON DELETE CASCADE,
          phone_e164 text NOT NULL CHECK (phone_e164 ~ '^\+[1-9][0-9]{7,14}$'),
          opted_in_at timestamptz NOT NULL DEFAULT now(),
          opted_out_at timestamptz,
          PRIMARY KEY (agency_id, phone_e164)
        );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS studio_whatsapp_opt_ins, studio_whatsapp_batches, studio_promotions, studio_insights, studio_post_metrics,
            studio_characters, studio_consents, studio_review_audit, studio_reviews, studio_settings, studio_job_costs, studio_provider_costs,
            studio_social_accounts, studio_post_events, studio_posts, studio_plan_grants, studio_limits, studio_credit_costs,
            studio_credit_entries, studio_assets, studio_jobs, studio_strategies, studio_brands CASCADE;
            ALTER TABLE module_plans DROP COLUMN IF EXISTS monthly_credits;
            DROP FUNCTION IF EXISTS studio_touch_updated_at(), studio_credit_entries_immutable(), studio_credit_entries_guard(),
            studio_post_events_guard(), studio_review_audit_immutable(), studio_characters_check_consent(), studio_consents_guard()');
    }
};



