import { describe, expect, it } from "vitest";
import {
  autopilotDue, EMPTY_HINTS, generateWeek, hintsFromInsightsRow, hintsText, nextWeekStart, pickAccount, publishDecision, READY_NOTE,
  type CronPost,
} from "./weekGen";

const NOW = new Date("2026-11-12T10:00:00Z");
const post = (o: Partial<CronPost> = {}): CronPost => ({
  id: "p1", status: "approved", scheduled_for: "2026-11-12T09:00:00Z", external_post_id: null, platform: "instagram", ...o,
});

describe("nextWeekStart", () => {
  it("gives the next Monday in Saudi time", () => {
    expect(nextWeekStart(new Date("2026-11-09T12:00:00Z"))).toBe("2026-11-16"); // Monday -> next Monday
    expect(nextWeekStart(new Date("2026-11-15T12:00:00Z"))).toBe("2026-11-16"); // Sunday
    expect(nextWeekStart(new Date("2026-11-15T22:00:00Z"))).toBe("2026-11-23"); // already Monday 01:00 in Riyadh
  });
});

describe("autopilotDue", () => {
  it("needs a ready brand, a strategy and an empty week", () => {
    expect(autopilotDue("ready", true, 0)).toBe(true);
    expect(autopilotDue("draft", true, 0)).toBe(false);
    expect(autopilotDue("ready", false, 0)).toBe(false);
    expect(autopilotDue("ready", true, 3)).toBe(false);
  });
});

describe("hints", () => {
  it("reads a stored Insights object", () => {
    const row = { summary: { more: [{ dim: "format", value: "carousel" }, { dim: "day", value: "thu" }], less: [{ dim: "hook", value: "plain" }] } };
    expect(hintsFromInsightsRow(row)).toEqual({ prefer: ["carousel"], avoid: ["plain"], bestDays: ["thu"], bestHours: [] });
  });
  it("reads ready hints and ignores junk", () => {
    expect(hintsFromInsightsRow({ traits: { prefer: ["short", 3], avoid: [] } }).prefer).toEqual(["short"]);
    expect(hintsFromInsightsRow({ summary: "x" })).toEqual(EMPTY_HINTS);
    expect(hintsFromInsightsRow(null)).toEqual(EMPTY_HINTS);
  });
  it("text is empty without hints", () => {
    expect(hintsText(EMPTY_HINTS)).toBe("");
    expect(hintsText({ ...EMPTY_HINTS, prefer: ["carousel"] })).toContain("carousel");
  });
});

describe("publishDecision", () => {
  const none = new Set<string>();
  it("only handles approved posts whose time has passed and that are not out yet", () => {
    expect(publishDecision(post({ status: "draft" }), null, false, none, NOW).action).toBe("skip");
    expect(publishDecision(post({ status: "in_review" }), null, false, none, NOW).action).toBe("skip");
    expect(publishDecision(post({ scheduled_for: null }), null, false, none, NOW).action).toBe("skip");
    expect(publishDecision(post({ scheduled_for: "2026-11-12T11:00:00Z" }), null, false, none, NOW).action).toBe("skip");
    expect(publishDecision(post({ external_post_id: "x" }), null, false, none, NOW).action).toBe("skip");
  });
  it("download -> ready_to_post note, written once", () => {
    expect(publishDecision(post(), { status: "connected" }, false, none, NOW)).toEqual({ action: "note", note: READY_NOTE });
    expect(publishDecision(post(), null, false, new Set([READY_NOTE]), NOW).action).toBe("skip");
  });
  it("blocked accounts get a note; api only when the app is approved", () => {
    expect(publishDecision(post(), { status: "revoked" }, false, none, NOW)).toEqual({ action: "note", note: "blocked: revoked" });
    expect(publishDecision(post(), { status: "connected" }, true, none, NOW).action).toBe("api");
  });
});

describe("pickAccount", () => {
  const accts = [
    { id: "a", agency_id: "g1", platform: "instagram", status: "needs_reconnect" },
    { id: "b", agency_id: "g1", platform: "instagram", status: "connected" },
    { id: "c", agency_id: "g2", platform: "instagram", status: "connected" },
  ];
  it("prefers a connected account of the same agency and platform", () => {
    expect(pickAccount(accts, "g1", "instagram")?.id).toBe("b");
    expect(pickAccount(accts, "g1", "tiktok")).toBeNull();
    expect(pickAccount(accts, "g1", null)).toBeNull();
  });
});

describe("generateWeek", () => {
  it("adds hints to the prompt, inserts drafts and queues each for review", async () => {
    const calls: { rpc: string[]; inserted: unknown[] } = { rpc: [], inserted: [] };
    const rowsFor: Record<string, unknown> = {
      studio_brands: { id: "b1", name: "TEST-BRAND", tone: null, notes: null },
      studio_strategies: null,
      studio_insights: { summary: { prefer: ["carousel"] } },
    };
    const db = {
      from(table: string) {
        const q = {
          select: () => q, eq: () => q, order: () => q, limit: () => q,
          maybeSingle: async () => ({ data: rowsFor[table] ?? null }),
          insert: (rows: Record<string, unknown>[]) => {
            calls.inserted = rows;
            return { select: async () => ({ data: rows.map((r, i) => ({ ...r, id: `p${i}` })), error: null }) };
          },
        };
        return q;
      },
      async rpc(name: string, args: { p_post: string }) {
        calls.rpc.push(`${name}:${args.p_post}`);
        return { data: args.p_post === "p0" ? "rev1" : null, error: null };
      },
    };
    let userPrompt = "";
    const one = { title: "T", caption: "C", hashtags: ["x"], format: "image", headline: "H", cta: "A", prompt: "P", day: "Mon" };
    const out = await generateWeek(db, { agencyId: "g1", brandId: "b1", weekStart: "2026-11-16", language: "en", count: 2 }, async (o) => {
      userPrompt = o.user;
      return JSON.stringify({ posts: [one, one] });
    });
    expect(userPrompt).toContain("carousel");
    expect(calls.inserted).toHaveLength(2);
    expect(calls.rpc).toEqual(["studio_queue_review:p0", "studio_queue_review:p1"]);
    expect(out.map((p) => p.status)).toEqual(["in_review", "draft"]);
  });
});
