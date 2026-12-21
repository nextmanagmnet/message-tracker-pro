import { describe, expect, it } from "vitest";
import { alerts, byPlatform, campaignLines, dailyLeads, deltaPct, platformStatus, totalsFor, type CampaignRow, type LeadRow } from "./dashboard";

const lead = (o: Partial<LeadRow>): LeadRow => ({ created_at: "2026-11-09T10:00:00Z", stage: "new", ad_platform: null, order_value: null, campaign_id: null, ...o });
const camp = (o: Partial<CampaignRow>): CampaignRow => ({ platform: "tiktok", campaign_id: "C1", campaign_name: "One", spend: 0, clicks: 0, impressions: 0, ...o });

describe("totalsFor", () => {
  it("counts real leads, orders, revenue, cost per lead and return", () => {
    const t = totalsFor([lead({ stage: "real" }), lead({ stage: "client", order_value: 100 }), lead({ stage: "new" })], 50);
    expect(t).toMatchObject({ leads: 3, realLeads: 2, orders: 1, revenue: 100, costPerLead: 25, roas: 2 });
  });
  it("gives null, not infinity, when there is nothing to divide by", () => {
    const t = totalsFor([lead({})], 0);
    expect(t.costPerLead).toBeNull();
    expect(t.roas).toBeNull();
  });
});

describe("byPlatform and campaignLines", () => {
  const leads = [
    lead({ ad_platform: "tiktok", campaign_id: "C1", stage: "client", order_value: 300 }),
    lead({ ad_platform: "meta", campaign_id: "M1", stage: "real" }),
    lead({ ad_platform: null, stage: "real" }),
  ];
  const campaigns = [camp({ spend: 100 }), camp({ platform: "meta", campaign_id: "M1", campaign_name: null, spend: 40 })];
  it("splits tiktok, meta and organic", () => {
    const p = byPlatform(leads, campaigns);
    expect(p.tiktok).toMatchObject({ spend: 100, leads: 1, revenue: 300, roas: 3, campaigns: 1 });
    expect(p.meta).toMatchObject({ spend: 40, realLeads: 1, costPerLead: 40 });
    expect(p.organic).toMatchObject({ spend: 0, leads: 1 });
  });
  it("orders campaigns by return and falls back to the id for a missing name", () => {
    const l = campaignLines(leads, campaigns);
    expect(l[0].id).toBe("C1");
    expect(l[1].name).toBe("M1");
  });
});

describe("dailyLeads", () => {
  it("zero-fills the window and ignores leads outside it", () => {
    const now = new Date("2026-11-10T12:00:00Z");
    const d = dailyLeads([lead({ created_at: "2026-11-10T01:00:00Z", stage: "real" }), lead({ created_at: "2026-10-01T01:00:00Z" })], 3, now);
    expect(d.map((x) => x.day)).toEqual(["2026-11-08", "2026-11-09", "2026-11-10"]);
    expect(d.map((x) => x.leads)).toEqual([0, 0, 1]);
    expect(d[2].real).toBe(1);
  });
});

describe("deltaPct, alerts, status", () => {
  it("compares with the earlier period only when there is one", () => {
    expect(deltaPct(15, 10)).toBe(50);
    expect(deltaPct(5, 0)).toBeNull();
  });
  it("flags spend without leads, low return and good return; ignores tiny spend", () => {
    const lines = campaignLines(
      [lead({ ad_platform: "tiktok", campaign_id: "B", stage: "client", order_value: 10 }), lead({ ad_platform: "tiktok", campaign_id: "G", stage: "client", order_value: 500 })],
      [camp({ campaign_id: "A", campaign_name: "A", spend: 30 }), camp({ campaign_id: "B", campaign_name: "B", spend: 50 }), camp({ campaign_id: "G", campaign_name: "G", spend: 100 }), camp({ campaign_id: "T", campaign_name: "T", spend: 2 })],
    );
    expect(alerts(lines).map((a) => `${a.kind}:${a.name}`).sort()).toEqual(["goodReturn:G", "lowReturn:B", "spendNoLeads:A"]);
  });
  it("judges a platform only once it has spend", () => {
    expect(platformStatus(totalsFor([], 0))).toBe("none");
    expect(platformStatus(totalsFor([lead({ stage: "client", order_value: 100 })], 20))).toBe("on");
    expect(platformStatus(totalsFor([lead({ stage: "client", order_value: 10 })], 20))).toBe("below");
  });
});
