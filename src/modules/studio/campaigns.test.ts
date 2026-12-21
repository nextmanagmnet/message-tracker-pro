import { describe, expect, it } from "vitest";
import { canCancel, matchStats, maxSpend, primaryAction, sortPromotions } from "./campaigns";

describe("campaigns", () => {
  it("picks the right primary action", () => {
    expect(primaryAction({ status: "requested", launch_id: null })).toBe("approve");
    expect(primaryAction({ status: "approved", launch_id: null })).toBe("launch");
    expect(primaryAction({ status: "approved", launch_id: "x" })).toBe("continue");
    expect(primaryAction({ status: "failed", launch_id: null })).toBe("launch");
    expect(primaryAction({ status: "launched", launch_id: null })).toBeNull();
    expect(primaryAction({ status: "launching", launch_id: null })).toBeNull();
  });
  it("cancels only before launch", () => {
    expect(canCancel("approved")).toBe(true);
    expect(canCancel("launched")).toBe(false);
    expect(canCancel("launching")).toBe(false);
  });
  it("computes the agreed maximum", () => {
    expect(maxSpend({ daily_budget_usd: "12.5", days: 3 })).toBe(37.5);
  });
  it("matches stats by external id only", () => {
    const rows = [{ campaign_id: "A", spend: "4.5", clicks: 9 }, { campaign_id: "B", spend: 1, real_conversations: 2 }];
    expect(matchStats({ external_campaign_id: null }, rows)).toBeNull();
    expect(matchStats({ external_campaign_id: "Z" }, rows)).toBeNull();
    expect(matchStats({ external_campaign_id: "A" }, rows)).toEqual({ spend: 4.5, results: 9, resultKind: "clicks" });
    expect(matchStats({ external_campaign_id: "B" }, rows)?.resultKind).toBe("chats");
  });
  it("sorts newest first, cancelled last", () => {
    const l = sortPromotions([
      { status: "cancelled" as const, created_at: "2026-03" },
      { status: "launched" as const, created_at: "2026-01" },
      { status: "requested" as const, created_at: "2026-02" },
    ]);
    expect(l.map((x) => x.created_at)).toEqual(["2026-02", "2026-01", "2026-03"]);
  });
});
