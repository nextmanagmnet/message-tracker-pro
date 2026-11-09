/** One row of the admin_studio_usage RPC. */
export interface UsageRow {
  agency_id: string;
  agency_name: string;
  jobs: Record<string, Record<string, number>>;
  jobs_total: number;
  jobs_failed: number;
  credits_used: number;
  cost_usd: number;
  plan_price_usd: number;
  today_credits: number;
  daily_cap: number | null;
}

/** Plan prices are monthly; scale to the selected range (inclusive days / 30). */
export const proratedPrice = (monthly: number, from: string, to: string): number => {
  const days = Math.round((Date.parse(to) - Date.parse(from)) / 86_400_000) + 1;
  return (monthly * Math.max(days, 0)) / 30;
};

/** Margin as a percent of revenue; null when there is no revenue to compare against. */
export const marginPct = (revenue: number, cost: number): number | null =>
  revenue > 0 ? ((revenue - cost) / revenue) * 100 : null;

export const failedPct = (total: number, failed: number): number => (total > 0 ? (failed / total) * 100 : 0);

export type Flag = "negative" | "low" | "cap" | null;
/** Negative/low margin wins over near-cap. lowBelow (percent) and capAt (fraction of the daily cap) are thresholds. */
export const flagRow = (margin: number | null, today: number, cap: number | null, lowBelow = 20, capAt = 0.8): Flag => {
  if (margin !== null && margin < 0) return "negative";
  if (margin !== null && margin < lowBelow) return "low";
  if (cap && cap > 0 && today / cap >= capAt) return "cap";
  return null;
};

export interface Computed extends UsageRow {
  revenue: number;
  margin: number | null;
  failed_pct: number;
  flag: Flag;
}

export const computeRows = (rows: UsageRow[], from: string, to: string): Computed[] =>
  rows.map((r) => {
    const revenue = proratedPrice(Number(r.plan_price_usd), from, to);
    const cost = Number(r.cost_usd);
    const margin = marginPct(revenue, cost);
    return {
      ...r,
      cost_usd: cost,
      revenue,
      margin,
      failed_pct: failedPct(r.jobs_total, r.jobs_failed),
      flag: flagRow(margin, r.today_credits, r.daily_cap),
    };
  });

export const totals = (rows: Computed[]) => {
  const sum = (f: (r: Computed) => number) => rows.reduce((a, r) => a + f(r), 0);
  const jobs = sum((r) => r.jobs_total);
  const failed = sum((r) => r.jobs_failed);
  const revenue = sum((r) => r.revenue);
  const cost = sum((r) => r.cost_usd);
  return {
    jobs,
    failed,
    failed_pct: failedPct(jobs, failed),
    credits: sum((r) => r.credits_used),
    cost,
    revenue,
    margin: marginPct(revenue, cost),
  };
};

const cell = (v: string | number | null): string => {
  let s = v === null ? "" : String(v);
  // Neutralise spreadsheet formula injection in text cells.
  if (typeof v === "string" && /^[=+\-@\t\r]/.test(s)) s = "'" + s;
  return /[",\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
};

/** CSV text with a header row; cells are quoted and formula-neutralised. */
export const buildCsv = (header: string[], lines: (string | number | null)[][]): string =>
  [header, ...lines].map((l) => l.map(cell).join(",")).join("\r\n");

/** Flattens {kind:{status:n}} to "image/done:3; video/failed:1". */
export const jobsSummary = (jobs: UsageRow["jobs"]): string =>
  Object.entries(jobs)
    .flatMap(([k, st]) => Object.entries(st).map(([s, n]) => `${k}/${s}:${n}`))
    .join("; ");

/** Parses an admin-typed non-negative unit cost (up to 6 decimals); null if invalid. */
export const parseUnitCost = (s: string): number | null => {
  const t = s.trim();
  if (!/^\d+(\.\d{1,6})?$/.test(t)) return null;
  const n = Number(t);
  return n < 1e6 ? n : null;
};
