import { describe, expect, it } from "vitest";
import {
  computeInsights, hookStyle, lengthBucket, tagsBucket, hourBucket, scoreMetric, latestMetrics, traitsOf, nextBatchHints,
  MIN_GROUP_POSTS, MIN_TOTAL_POSTS, type InsightMetric, type InsightPost,
} from "./insights";

// 2026-01-05 is a Monday; 09:00 UTC = 12:00 Saudi time (afternoon)
const mk = (i: number, format: string, chats: number, extra: Partial<InsightPost> = {}) => {
  const post: InsightPost = { id: `p${i}`, format, caption: "fake caption", hashtags: [], scheduled_for: "2026-01-05T09:00:00Z", ...extra };
  const m: InsightMetric = { post_id: post.id, chats };
  return { post, m };
};

describe("classifiers", () => {
  it("hook styles", () => {
    expect(hookStyle("Why do fake things happen")).toBe("question");
    expect(hookStyle("هل جربت قهوتنا الجديدة")).toBe("question");
    expect(hookStyle("3 tips for fake stuff")).toBe("number");
    expect(hookStyle("خصم ٢٠٪ اليوم فقط")).toBe("offer");
    expect(hookStyle("Our new fake shop")).toBe("plain");
    expect(hookStyle("")).toBe("plain");
    expect(hookStyle(null)).toBe("plain");
  });
  it("buckets", () => {
    expect(lengthBucket("x".repeat(79))).toBe("short");
    expect(lengthBucket("x".repeat(80))).toBe("medium");
    expect(lengthBucket("x".repeat(251))).toBe("long");
    expect(tagsBucket([])).toBe("none");
    expect(tagsBucket(["a", "b", "c", "d", "e"])).toBe("few");
    expect(tagsBucket(Array(6).fill("a"))).toBe("many");
    expect([4, 5, 11, 12, 16, 17, 21, 22].map(hourBucket)).toEqual(["night", "morning", "morning", "afternoon", "afternoon", "evening", "evening", "night"]);
  });
  it("weekday and hour use Saudi time", () => {
    const t = traitsOf({ id: "a", scheduled_for: "2026-01-05T22:00:00Z" }); // 01:00 Tuesday in KSA
    expect(t.day).toBe("tue");
    expect(t.hour).toBe("night");
    expect(traitsOf({ id: "a" }).day).toBeNull();
  });
  it("scores with weights, ignores junk", () => {
    expect(scoreMetric({ post_id: "a", orders: 1, chats: 2, likes: 3 })).toBe(10 + 10 + 3);
    expect(scoreMetric({ post_id: "a", orders: null, chats: -4, likes: NaN })).toBe(0);
  });
  it("keeps the latest numbers per post", () => {
    const l = latestMetrics([
      { post_id: "a", captured_at: "2026-01-02", chats: 1 }, { post_id: "a", captured_at: "2026-01-09", chats: 9 }, { post_id: "a", captured_at: "2026-01-05", chats: 5 },
    ]);
    expect(l.get("a")?.chats).toBe(9);
  });
});

describe("computeInsights", () => {
  it("claims nothing below the total minimum", () => {
    const rows = Array.from({ length: MIN_TOTAL_POSTS - 1 }, (_, i) => mk(i, i % 2 ? "carousel" : "image", i % 2 ? 50 : 1));
    const ins = computeInsights(rows.map((r) => r.post), rows.map((r) => r.m));
    expect(ins.enough).toBe(false);
    expect(ins.more).toEqual([]);
    expect(ins.less).toEqual([]);
  });
  it("ignores posts without numbers", () => {
    const r = mk(1, "image", 5);
    expect(computeInsights([r.post, { id: "none" }], [r.m]).postsMeasured).toBe(1);
  });
  it("finds a winner and a loser when each group has enough posts", () => {
    const c = Array.from({ length: MIN_GROUP_POSTS }, (_, i) => mk(i, "carousel", 20));
    const s = Array.from({ length: MIN_GROUP_POSTS }, (_, i) => mk(10 + i, "image", 2));
    const all = [...c, ...s];
    const ins = computeInsights(all.map((r) => r.post), all.map((r) => r.m));
    expect(ins.enough).toBe(true);
    expect(ins.more[0]).toMatchObject({ dim: "format", value: "carousel", n: 3 });
    expect(ins.less[0]).toMatchObject({ dim: "format", value: "image" });
    expect(nextBatchHints(ins)).toMatchObject({ prefer: ["carousel"], avoid: ["image"], bestDays: [] });
  });
  it("does not crown a group that is too small", () => {
    const c = [mk(0, "carousel", 100), mk(1, "carousel", 100)]; // only 2 posts
    const s = Array.from({ length: 5 }, (_, i) => mk(10 + i, "image", 2));
    const all = [...c, ...s];
    const ins = computeInsights(all.map((r) => r.post), all.map((r) => r.m));
    expect(ins.more.find((f) => f.value === "carousel")).toBeUndefined();
    expect(ins.more).toEqual([]); // only one comparable format group
  });
  it("reports best days", () => {
    const mon = Array.from({ length: 3 }, (_, i) => mk(i, "image", 30, { scheduled_for: "2026-01-05T09:00:00Z" }));
    const wed = Array.from({ length: 3 }, (_, i) => mk(10 + i, "image", 2, { scheduled_for: "2026-01-07T09:00:00Z" }));
    const all = [...mon, ...wed];
    const h = nextBatchHints(computeInsights(all.map((r) => r.post), all.map((r) => r.m)));
    expect(h.bestDays).toEqual(["mon"]);
    expect(h.prefer).toEqual([]);
  });
  it("handles empty input", () => {
    const ins = computeInsights([], []);
    expect(ins.postsMeasured).toBe(0);
    expect(nextBatchHints(ins)).toEqual({ prefer: [], avoid: [], bestDays: [], bestHours: [] });
  });
});
