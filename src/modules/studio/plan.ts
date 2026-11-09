export type Reason = "plan_grant" | "purchase" | "reserve" | "refund" | "adjustment";
export type CreditEntry = { id: string; delta: number; reason: Reason | string; note: string | null; created_at: string };
export type CreditCost = { kind: string; quality: string; credits: number };

const REASONS: string[] = ["plan_grant", "purchase", "reserve", "refund", "adjustment"];

/** i18n key (under studioPlan) for a ledger reason; unknown reasons fall back to adjustment. */
export const reasonKey = (r: string) => `reason.${REASONS.includes(r) ? r : "adjustment"}`;

/** Entries created in the same calendar month (local time) as `now`. */
export function thisMonth<T extends { created_at: string }>(entries: T[], now = new Date()): T[] {
  return entries.filter((e) => {
    const d = new Date(e.created_at);
    return d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth();
  });
}

/** Sum of delta and count per reason, in a fixed reason order (unknown reasons last). */
export function groupByReason(entries: { reason: string; delta: number }[]): { reason: string; total: number; count: number }[] {
  const m = new Map<string, { reason: string; total: number; count: number }>();
  for (const e of entries) {
    const g = m.get(e.reason) ?? { reason: e.reason, total: 0, count: 0 };
    g.total += e.delta;
    g.count += 1;
    m.set(e.reason, g);
  }
  const known = REASONS.filter((r) => m.has(r)).map((r) => m.get(r)!);
  return known.concat([...m.values()].filter((g) => !REASONS.includes(g.reason)));
}

export const cheapestCost = (costs: CreditCost[]): number | null =>
  costs.length ? Math.min(...costs.map((c) => c.credits)) : null;

/** Low = can't afford even the cheapest thing. Unknown balance or no costs -> not low. */
export function isLowCredit(balance: number | null, costs: CreditCost[]): boolean {
  const c = cheapestCost(costs);
  return balance !== null && c !== null && balance < c;
}

/** Signed number with explicit +, e.g. "+50" / "-5". */
export const formatDelta = (n: number, locale: string) =>
  new Intl.NumberFormat(locale, { signDisplay: "exceptZero" }).format(n);

export const formatDate = (iso: string, locale: string) =>
  new Intl.DateTimeFormat(locale, { dateStyle: "medium" }).format(new Date(iso));

export const formatPrice = (usd: number, locale: string) =>
  new Intl.NumberFormat(locale, { style: "currency", currency: "USD", maximumFractionDigits: 2 }).format(usd);
