import { describe, expect, it } from "vitest";
import { buildCsv, computeRows, flagRow, jobsSummary, marginPct, parseUnitCost, proratedPrice, totals, type UsageRow } from "./admin";

const row = (o: Partial<UsageRow>): UsageRow => ({
  agency_id: "A",
  agency_name: "Test A",
  jobs: {},
  jobs_total: 0,
  jobs_failed: 0,
  credits_used: 0,
  cost_usd: 0,
  plan_price_usd: 0,
  today_credits: 0,
  daily_cap: 100,
  ...o,
});

describe("admin helpers", () => {
  it("prorates monthly price by inclusive days", () => {
    expect(proratedPrice(30, "2026-01-01", "2026-01-01")).toBe(1);
    expect(proratedPrice(30, "2026-01-01", "2026-01-30")).toBe(30);
  });
  it("margin", () => {
    expect(marginPct(100, 25)).toBe(75);
    expect(marginPct(0, 5)).toBeNull();
    expect(marginPct(10, 15)).toBe(-50);
  });
  it("flags", () => {
    expect(flagRow(-1, 0, 100)).toBe("negative");
    expect(flagRow(10, 0, 100)).toBe("low");
    expect(flagRow(50, 80, 100)).toBe("cap");
    expect(flagRow(null, 10, 100)).toBeNull();
    expect(flagRow(50, 5, null)).toBeNull();
  });
  it("computes rows and totals", () => {
    const rows = computeRows(
      [row({ plan_price_usd: 30, cost_usd: 10, jobs_total: 4, jobs_failed: 1 }), row({ agency_id: "B", cost_usd: 2 })],
      "2026-01-01",
      "2026-01-30",
    );
    expect(rows[0].margin).toBeCloseTo(66.67, 1);
    expect(rows[0].failed_pct).toBe(25);
    const t = totals(rows);
    expect(t.cost).toBe(12);
    expect(t.revenue).toBe(30);
  });
  it("csv quotes and neutralises formulas", () => {
    expect(buildCsv(["a", "b"], [["x,y", "=SUM(1)"], [1, null]])).toBe("a,b\r\n\"x,y\",'=SUM(1)\r\n1,");
  });
  it("jobs summary and unit cost parsing", () => {
    expect(jobsSummary({ image: { done: 3 }, video: { failed: 1 } })).toBe("image/done:3; video/failed:1");
    expect(parseUnitCost("0.0125")).toBe(0.0125);
    expect(parseUnitCost("-1")).toBeNull();
    expect(parseUnitCost("")).toBeNull();
  });
});
