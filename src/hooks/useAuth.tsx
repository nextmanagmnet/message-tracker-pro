import { useState, useEffect, useCallback, useMemo, createContext, useContext, ReactNode } from "react";
import { api, getToken, setToken } from "@/lib/api";
import { setMonitoringUser } from "@/lib/monitoring";

interface Profile {
  id: string;
  email: string;
  full_name: string | null;
  avatar_url: string | null;
}

/** What the app reads of the signed-in login (same names the Supabase user had). */
export interface AuthUser {
  id: string;
  email: string;
  email_confirmed_at: string | null;
  user_metadata: { full_name?: string; needs_password?: boolean };
}

export interface MembershipRow {
  id: string;
  user_id: string;
  agency_id: string;
  role: "owner" | "admin" | "viewer" | "client";
  client_id: string | null;
  permissions: string[] | null;
}

/** GET /api/me (also what login, register and accept-invite answer next to `token`). */
export interface Me {
  user: AuthUser;
  profile: Profile | null;
  membership: MembershipRow | null;
  memberships: MembershipRow[];
  agency: { id: string; name: string; account_type?: "individual" | "agency" | null } | null;
  clients: { id: string; agency_id: string; name: string; created_at: string }[];
  modules: { module_id: string; status: string }[];
  isPlatformAdmin: boolean;
}
export type SessionPayload = Me & { token: string };

interface AuthContextType {
  user: AuthUser | null;
  session: { access_token: string } | null;
  profile: Profile | null;
  /** The whole /me answer (membership, agency, clients, modules, isPlatformAdmin). */
  me: Me | null;
  loading: boolean;
  signIn: (email: string, password: string) => Promise<void>;
  /** Adopt a session answered by register / accept-invite. */
  adopt: (payload: SessionPayload) => void;
  /** Re-read /me (after the membership, agency or clients changed). */
  reload: () => Promise<void>;
  signOut: () => Promise<void>;
}

const AuthContext = createContext<AuthContextType | undefined>(undefined);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [me, setMe] = useState<Me | null>(null);
  const [loading, setLoading] = useState(() => !!getToken());
  const user = me?.user ?? null;

  useEffect(() => {
    setMonitoringUser(user?.id ?? null);
  }, [user?.id]);

  useEffect(() => {
    if (!getToken()) return;
    api
      .get<Me>("me")
      .then(setMe)
      .catch(() => setToken(null))
      .finally(() => setLoading(false));
  }, []);

  const adopt = useCallback((p: SessionPayload) => {
    setToken(p.token);
    setMe(p);
  }, []);
  const signIn = useCallback(
    async (email: string, password: string) => adopt(await api.post<SessionPayload>("login", { email, password })),
    [adopt],
  );
  const reload = useCallback(async () => setMe(await api.get<Me>("me")), []);
  const signOut = useCallback(async () => {
    await api.post("logout").catch(() => undefined);
    setToken(null);
    setMe(null);
  }, []);

  const value = useMemo(
    () => ({
      user,
      session: me ? { access_token: getToken() ?? "" } : null,
      profile: me?.profile ?? null,
      me,
      loading,
      signIn,
      adopt,
      reload,
      signOut,
    }),
    [user, me, loading, signIn, adopt, reload, signOut],
  );
  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

// The provider and its hook share the private context; splitting them would just export the context instead.
// eslint-disable-next-line react-refresh/only-export-components
export function useAuth() {
  const context = useContext(AuthContext);
  if (context === undefined) {
    throw new Error("useAuth must be used within an AuthProvider");
  }
  return context;
}
