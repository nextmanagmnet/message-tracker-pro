import { useQuery } from "@tanstack/react-query";
import { supabase } from "@/integrations/supabase/client";
import { useAgency } from "@/hooks/useAgency";
import { useAuth } from "@/hooks/useAuth";
import { enabledModules, type ModuleId } from "@/modules/registry";

// The module tables are not in the generated database types yet (regenerate after the migration is applied).
// eslint-disable-next-line @typescript-eslint/no-explicit-any
export const db = supabase as any;

/** Modules the signed-in customer has. Never throws: if the tables don't exist yet it is just the original product. */
export function useModules(): { modules: ModuleId[]; loading: boolean } {
  const { agency } = useAgency();
  const q = useQuery({
    queryKey: ["modules", agency?.id],
    enabled: !!agency?.id,
    staleTime: 60_000,
    queryFn: async () => {
      const { data, error } = await db.from("agency_modules").select("module_id,status").eq("agency_id", agency!.id);
      return enabledModules(error ? null : data);
    },
  });
  return { modules: q.data ?? ["ads"], loading: !!agency?.id && q.isLoading };
}

/** True for WOB staff who manage every customer. The server decides; this only shows or hides the menu. */
export function usePlatformAdmin(): { isPlatformAdmin: boolean; loading: boolean } {
  const { user } = useAuth();
  const q = useQuery({
    queryKey: ["platform-admin", user?.id],
    enabled: !!user?.id,
    staleTime: 300_000,
    queryFn: async () => {
      const { data, error } = await db.rpc("is_platform_admin");
      return !error && data === true;
    },
  });
  return { isPlatformAdmin: q.data === true, loading: !!user?.id && q.isLoading };
}
