import { describe, expect, it, vi } from "vitest";
import { activate, adSetBody, budgetProblem, campaignBody, createPausedAd, MetaNotConfiguredError, targeting, type MetaPromotion } from "./metaPublish";

const p: MetaPromotion = {
  name: "Test", objective: "messages", dailyBudgetUsd: 12.5, days: 3, imageUrl: "https://x.test/a.png",
  message: "hi", headline: "h", pageId: "PAGE",
  audience: { country: "lb", age_min: 20, age_max: 40, gender: "female" },
};

describe("metaPublish", () => {
  it("rejects budgets over the cap and bad days", () => {
    expect(budgetProblem(1000, 7)).toBeNull();
    expect(budgetProblem(1001, 7)).toMatch(/maximum/);
    expect(budgetProblem(5, 0)).toMatch(/days/);
  });
  it("builds paused bodies in minor units", () => {
    expect(campaignBody(p).status).toBe("PAUSED");
    const s = adSetBody(p, "C1", new Date("2026-01-01T00:00:00Z"));
    expect(s.daily_budget).toBe(1250);
    expect(s.status).toBe("PAUSED");
    expect(s.end_time).toBe("2026-01-04T00:00:00.000Z");
    expect(targeting(p.audience)).toMatchObject({ geo_locations: { countries: ["LB"] }, genders: [2] });
  });
  it("throws a clear not-configured error without a token", async () => {
    await expect(createPausedAd({ adAccountId: "1", accessToken: null }, p)).rejects.toBeInstanceOf(MetaNotConfiguredError);
  });
  it("creates four paused objects, then activates only on request", async () => {
    let n = 0;
    const mock = vi.fn(async () => new Response(JSON.stringify({ id: `id${++n}` }), { status: 200 }));
    const f = mock as unknown as typeof fetch;
    const creds = { adAccountId: "99", accessToken: "tok" };
    const ids = await createPausedAd(creds, p, f);
    expect(ids).toEqual({ campaignId: "id1", adSetId: "id2", creativeId: "id3", adId: "id4" });
    expect(mock).toHaveBeenCalledTimes(4);
    expect(String((mock.mock.calls as unknown[][])[0][0])).toContain("act_99/campaigns");
    await activate(creds, ids, f);
    expect(mock).toHaveBeenCalledTimes(7);
  });
});
