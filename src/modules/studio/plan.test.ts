import { describe, expect, it } from "vitest";
import { cheapestCost, groupByReason, isLowCredit, reasonKey, thisMonth } from "./plan";

const now = new Date(2026, 10, 15);
const e = (reason: string, delta: number, created_at: string) => ({ id: reason + created_at, reason, delta, note: null, created_at });

describe("plan helpers", () => {
  it("keeps only this month", () => {
    const r = thisMonth([e("reserve", -5, "2026-11-02T10:00:00"), e("reserve", -5, "2026-10-30T10:00:00")], now);
    expect(r).toHaveLength(1);
  });
  it("groups by reason in fixed order", () => {
    const g = groupByReason([e("reserve", -5, "x"), e("plan_grant", 50, "x"), e("reserve", -2, "x")]);
    expect(g.map((x) => x.reason)).toEqual(["plan_grant", "reserve"]);
    expect(g[1]).toMatchObject({ total: -7, count: 2 });
  });
  it("low credit", () => {
    const costs = [{ kind: "image", quality: "fast", credits: 2 }, { kind: "video", quality: "best", credits: 80 }];
    expect(cheapestCost(costs)).toBe(2);
    expect(isLowCredit(1, costs)).toBe(true);
    expect(isLowCredit(2, costs)).toBe(false);
    expect(isLowCredit(0, [])).toBe(false);
    expect(isLowCredit(null, costs)).toBe(false);
  });
  it("reason key falls back", () => {
    expect(reasonKey("refund")).toBe("reason.refund");
    expect(reasonKey("weird")).toBe("reason.adjustment");
  });
});
