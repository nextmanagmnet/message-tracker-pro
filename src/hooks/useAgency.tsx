import { useState, useEffect, useCallback, useRef, createContext, useContext, ReactNode } from "react";
import { api, LimitError } from "@/lib/api";
import { useAuth } from "./useAuth";

export type AccountType = "individual" | "agency";

/** What an admin can be limited to. Owners always have all of them. Mirrors has_agency_permission in the database. */
export const PERMISSIONS = ["clients", "funding", "ad_accounts", "campaigns"] as const;
export type Permission = (typeof PERMISSIONS)[number];

export type CreateClientResult = { client: Client | null; limitReached: boolean };

interface Agency {
  id: string;
  name: string;
  account_type?: AccountType | null;
}

interface AgencyMember {
  id: string;
  user_id: string;
  agency_id: string;
  role: "owner" | "admin" | "viewer" | "client";
  client_id?: string | null;
  /** Admins only. null = every permission (admins from before permissions existed). */
  permissions?: string[] | null;
}

/** A user who linked their ad account to this agency. The agency sees campaign numbers only. */
export interface LinkedAccount {
  advertiser_id: string;
  advertiser_name: string;
  chats: number;
  clicks: number;
  client_id: string;
  currency: string;
  impressions: number;
  last_synced: string;
  link_id: string;
  linked_at: string;
  orders: number;
  qualified: number;
  real_chats: number;
  revenue: number;
  spend: number;
}

export interface Client {
  id: string;
  agency_id: string;
  name: string;
  created_at: string;
}

interface AgencyContextType {
  agency: Agency | null;
  membership: AgencyMember | null;
  clients: Client[];
  selectedClient: Client | null;
  setSelectedClient: (client: Client | null) => void;
  loading: boolean;
  accountType: AccountType;
  isIndividual: boolean;
  isOwner: boolean;
  isAdmin: boolean;
  canManage: boolean;
  /** Owners, or admins holding this permission. Hides the control; the server checks it again. */
  can: (permission: Permission) => boolean;
  /** A login that belongs to one client (invited by the agency), not agency staff. */
  isClientUser: boolean;
  /** Staff with edit rights, or the client user for their own client. */
  canManageClient: boolean;
  refreshClients: () => Promise<void>;
  /** Users linked through an invite (last 7 days of campaign numbers). Empty for individuals and client logins. */
  linkedAccounts: LinkedAccount[];
  linkedLoading: boolean;
  refreshLinked: () => Promise<void>;
  createClient: (name: string) => Promise<CreateClientResult>;
  updateClient: (clientId: string, name: string) => Promise<boolean>;
  deleteClient: (clientId: string) => Promise<boolean>;
}

const AgencyContext = createContext<AgencyContextType | undefined>(undefined);

async function loadClients(agencyId: string): Promise<Client[] | null> {
  try {
    return await api.get<Client[]>(`agencies/${agencyId}/clients`);
  } catch (error) {
    console.error("Error fetching clients:", error);
    return null;
  }
}

export function AgencyProvider({ children }: { children: ReactNode }) {
  const { user, me, loading: authLoading, reload } = useAuth();
  const [agency, setAgency] = useState<Agency | null>(null);
  const [membership, setMembership] = useState<AgencyMember | null>(null);
  const [clients, setClients] = useState<Client[]>([]);
  const [selectedClient, setSelectedClient] = useState<Client | null>(null);
  const [linkedAccounts, setLinkedAccounts] = useState<LinkedAccount[]>([]);
  const [linkedLoading, setLinkedLoading] = useState(false);

  const isOwner = membership?.role === "owner";
  const isAdmin = membership?.role === "admin";
  const canManage = isOwner || isAdmin;
  const can = (permission: Permission) =>
    isOwner || (isAdmin && (membership?.permissions == null || membership.permissions.includes(permission)));
  const isClientUser = membership?.role === "client";
  const canManageClient = canManage || isClientUser;
  // Rows created before account types existed are agencies.
  const accountType: AccountType = agency?.account_type === "individual" ? "individual" : "agency";
  const isIndividual = accountType === "individual";

  const userId = user?.id ?? null;
  const agencyId = agency?.id ?? null;
  const hasLinks = !!agencyId && !isIndividual && !isClientUser;

  const refreshLinked = useCallback(async () => {
    if (!agencyId || !hasLinks) return;
    try {
      const data = await api.get<LinkedAccount[]>(`agencies/${agencyId}/linked-accounts`);
      setLinkedAccounts([...data].sort((a, b) => Number(b.spend) - Number(a.spend)));
    } catch (error) {
      console.error("Error fetching linked accounts:", error);
    }
  }, [agencyId, hasLinks]);

  // Load once per agency; screens call refreshLinked again when they open so a freshly accepted invite shows up.
  useEffect(() => {
    if (!hasLinks) {
      setLinkedAccounts([]);
      return;
    }
    setLinkedLoading(true);
    void refreshLinked().finally(() => setLinkedLoading(false));
  }, [hasLinks, refreshLinked]);

  // The agency, membership and clients come with /me. A login whose invite is still pending claims it once.
  const [claiming, setClaiming] = useState(false);
  const claimed = useRef<string | null>(null);
  useEffect(() => {
    if (!me || me.membership || claimed.current === me.user.id) return;
    claimed.current = me.user.id;
    setClaiming(true);
    api
      .post<{ accepted: string | null }>("invites/accept")
      .then((r) => r.accepted && reload())
      .catch((e) => console.error("Error accepting invite:", e))
      .finally(() => setClaiming(false));
  }, [me, reload]);

  useEffect(() => {
    setAgency(me?.agency ?? null);
    setMembership(me?.membership ?? null);
    setClients(me?.clients ?? []);
    setSelectedClient((prev) => me?.clients.find((c) => c.id === prev?.id) ?? me?.clients[0] ?? null);
  }, [me]);
  const loading = authLoading || claiming;

  const refreshClients = async () => {
    if (!agency) return;
    // Client logins only ever see their own client (that is what /me carries); staff list the agency's.
    if (isClientUser) return reload();
    const loaded = await loadClients(agency.id);
    if (!loaded) return;
    setClients(loaded);
    // Auto-select first client if none selected
    setSelectedClient((prev) => prev ?? loaded[0] ?? null);
  };

  const createClient = async (name: string): Promise<CreateClientResult> => {
    if (!agency || !can("clients")) return { client: null, limitReached: false };

    try {
      const data = await api.post<Client>(`agencies/${agency.id}/clients`, { name });
      await refreshClients();
      return { client: data, limitReached: false };
    } catch (error) {
      console.error("Error creating client:", error);
      return { client: null, limitReached: error instanceof LimitError };
    }
  };

  const updateClient = async (clientId: string, name: string): Promise<boolean> => {
    if (!can("clients")) return false;

    try {
      await api.patch(`clients/${clientId}`, { name });
    } catch (error) {
      console.error("Error updating client:", error);
      return false;
    }
    await refreshClients();
    return true;
  };

  const deleteClient = async (clientId: string): Promise<boolean> => {
    if (!can("clients")) return false;

    try {
      await api.delete(`clients/${clientId}`);
    } catch (error) {
      console.error("Error deleting client:", error);
      return false;
    }

    // Clear selection if deleted client was selected
    if (selectedClient?.id === clientId) {
      setSelectedClient(null);
    }

    await refreshClients();
    return true;
  };

  return (
    <AgencyContext.Provider
      value={{
        agency,
        membership,
        clients,
        selectedClient,
        setSelectedClient,
        loading,
        accountType,
        isIndividual,
        isOwner,
        isAdmin,
        canManage,
        can,
        isClientUser,
        canManageClient,
        refreshClients,
        linkedAccounts,
        linkedLoading,
        refreshLinked,
        createClient,
        updateClient,
        deleteClient,
      }}
    >
      {children}
    </AgencyContext.Provider>
  );
}

// The provider and its hook share the private context; splitting them would just export the context instead.
// eslint-disable-next-line react-refresh/only-export-components
export function useAgency() {
  const context = useContext(AgencyContext);
  if (context === undefined) {
    throw new Error("useAgency must be used within an AgencyProvider");
  }
  return context;
}
