import { useQuery } from "@tanstack/react-query";
import { useAgency } from "@/hooks/useAgency";
import { useAuth } from "@/hooks/useAuth";
import { api } from "@/lib/api";
import { enabledModules, type ModuleId } from "@/modules/registry";

/** Modules the signed-in customer has. Never throws: if the tables don't exist yet it is just the original product. */
export function useModules(): { modules: ModuleId[]; loading: boolean } {
  const { agency } = useAgency();
  const q = useQuery({
    queryKey: ["modules", agency?.id],
    enabled: !!agency?.id,
    staleTime: 60_000,
    queryFn: async () => {
      return enabledModules(await api.get<{ module_id: string; status: string }[]>(`agencies/${agency!.id}/modules`).catch(() => null));
    },
  });
  return { modules: q.data ?? ["ads"], loading: !!agency?.id && q.isLoading };
}

/** True for WOB staff who manage every customer. The server decides; this only shows or hides the menu. */
export function usePlatformAdmin(): { isPlatformAdmin: boolean; loading: boolean } {
  const { me, loading } = useAuth();
  return { isPlatformAdmin: me?.isPlatformAdmin === true, loading };
}
