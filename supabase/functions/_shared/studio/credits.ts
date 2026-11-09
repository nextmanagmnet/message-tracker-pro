// Pure mirror of the SQL in 20261117100000_studio_core.sql (studio_reserve_credits). The DB is the authority;
// use these to show costs / pre-check in the UI and edge functions.
export type StudioKind = "strategy" | "image" | "carousel" | "video" | "ugc";
export type StudioQuality = "fast" | "best";
export type CostRow = { kind: string; quality: string; credits: number };

/** Credits for a kind/quality, or null when the table has no such row. */
export function costFor(kind: string, quality: string, table: CostRow[]): number | null {
  return table.find((r) => r.kind === kind && r.quality === quality)?.credits ?? null;
}

/** True when today's net spend plus this cost would pass the cap. A null cap means no cap. */
export function wouldExceedCap(spentToday: number, cost: number, cap: number | null): boolean {
  return cap !== null && spentToday + cost > cap;
}

export function canAfford(balance: number, cost: number): boolean {
  return balance >= cost;
}
