-- Shell + modules: one login and one admin panel, several independent products ("modules").
-- A customer is an agency row (individuals are agencies too). Which module a customer has is agency_modules.
-- NOT applied to any database yet. Run it on a test copy first.

-- Platform admins (WOB staff who manage every customer). Only is_platform_admin() reads this table.
CREATE TABLE public.platform_admins (
  user_id uuid PRIMARY KEY REFERENCES auth.users(id) ON DELETE CASCADE,
  created_at timestamptz NOT NULL DEFAULT now()
);
ALTER TABLE public.platform_admins ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON public.platform_admins FROM anon, authenticated;

-- Asks about the caller only, never an arbitrary user id.
CREATE OR REPLACE FUNCTION public.is_platform_admin()
RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path = ''
AS $$ SELECT EXISTS (SELECT 1 FROM public.platform_admins WHERE user_id = auth.uid()) $$;
REVOKE EXECUTE ON FUNCTION public.is_platform_admin() FROM PUBLIC, anon;
GRANT EXECUTE ON FUNCTION public.is_platform_admin() TO authenticated;

CREATE TABLE public.modules (
  id text PRIMARY KEY,
  name text NOT NULL,
  description text,
  sort int NOT NULL DEFAULT 0,
  active boolean NOT NULL DEFAULT true
);

CREATE TABLE public.module_plans (
  id text PRIMARY KEY,
  module_id text NOT NULL REFERENCES public.modules(id) ON DELETE CASCADE,
  name text NOT NULL,
  price_usd numeric(10,2) NOT NULL DEFAULT 0,
  active boolean NOT NULL DEFAULT true
);

CREATE TABLE public.agency_modules (
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  module_id text NOT NULL REFERENCES public.modules(id) ON DELETE CASCADE,
  plan_id text REFERENCES public.module_plans(id) ON DELETE SET NULL,
  status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'trial', 'off')),
  updated_at timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (agency_id, module_id)
);

ALTER TABLE public.modules ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.module_plans ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.agency_modules ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON public.modules, public.module_plans, public.agency_modules FROM anon;
GRANT SELECT ON public.modules, public.module_plans, public.agency_modules TO authenticated;
GRANT INSERT, UPDATE, DELETE ON public.modules, public.module_plans, public.agency_modules TO authenticated;

CREATE POLICY "Signed-in users read modules" ON public.modules FOR SELECT TO authenticated USING (true);
CREATE POLICY "Platform admins manage modules" ON public.modules FOR ALL TO authenticated
  USING (public.is_platform_admin()) WITH CHECK (public.is_platform_admin());

CREATE POLICY "Signed-in users read plans" ON public.module_plans FOR SELECT TO authenticated USING (true);
CREATE POLICY "Platform admins manage plans" ON public.module_plans FOR ALL TO authenticated
  USING (public.is_platform_admin()) WITH CHECK (public.is_platform_admin());

CREATE POLICY "Members read their modules" ON public.agency_modules FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Platform admins manage customer modules" ON public.agency_modules FOR ALL TO authenticated
  USING (public.is_platform_admin()) WITH CHECK (public.is_platform_admin());

-- The admin panel lists every customer.
CREATE POLICY "Platform admins read agencies" ON public.agencies FOR SELECT TO authenticated
  USING (public.is_platform_admin());

INSERT INTO public.modules (id, name, description, sort) VALUES
  ('ads', 'TikTok Ads', 'Campaigns, tracking, wallet and the team inbox', 1),
  ('studio', 'Studio', 'AI social media: brand, strategy, posts, videos and UGC', 2);

-- Everyone who exists today keeps the product they already use.
INSERT INTO public.agency_modules (agency_id, module_id)
SELECT id, 'ads' FROM public.agencies;

-- New customers get it too.
CREATE OR REPLACE FUNCTION public.give_default_module()
RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$ BEGIN
  INSERT INTO public.agency_modules (agency_id, module_id) VALUES (NEW.id, 'ads') ON CONFLICT DO NOTHING;
  RETURN NEW;
END $$;
REVOKE EXECUTE ON FUNCTION public.give_default_module() FROM PUBLIC, anon, authenticated;
CREATE TRIGGER agencies_default_module AFTER INSERT ON public.agencies
  FOR EACH ROW EXECUTE FUNCTION public.give_default_module();

-- To make yourself a platform admin (run once, in the SQL editor, with your own email):
--   INSERT INTO public.platform_admins SELECT id FROM auth.users WHERE email = '<your email>';
