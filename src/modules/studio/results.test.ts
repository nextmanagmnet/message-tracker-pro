import { describe, expect, it } from "vitest";
import {
  buildImport, matchPost, parseCount, parseCsv, postScores, sparkPoints, suggestMapping, topBottom, validateManual, weekStart, weeklyTrend,
} from "./results";

const posts = [
  { id: "p1", title: "Fake Launch", caption: "Fake launch caption here", headline: null },
  { id: "p2", title: "Second Fake", caption: "Another fake caption text", headline: null },
];

describe("numbers", () => {
  it("parses counts", () => {
    expect(parseCount("1,234")).toBe(1234);
    expect(parseCount("١٢٣")).toBe(123);
    expect(parseCount("12.6")).toBe(13);
    expect(parseCount("-3")).toBeNull();
    expect(parseCount("abc")).toBeNull();
    expect(parseCount("")).toBeNull();
  });
  it("validates the manual form", () => {
    expect(validateManual({ views: "100", chats: "", orders: "x", likes: "٥" })).toEqual({ values: { views: 100, likes: 5 }, errors: ["orders"] });
  });
});

describe("csv", () => {
  it("handles quotes, semicolons and BOM", () => {
    expect(parseCsv('﻿a,b\n"x, y","he said ""hi"""\n')).toEqual([["a", "b"], ["x, y", 'he said "hi"']]);
    expect(parseCsv("a;b\r\n1;2\r\n\r\n3;4")).toEqual([["a", "b"], ["1", "2"], ["3", "4"]]);
    expect(parseCsv("a\tb\n1\t2")).toEqual([["a", "b"], ["1", "2"]]);
  });
  it("suggests a mapping from English and Arabic headers, without reusing a target", () => {
    expect(suggestMapping(["Title", "Views", "الطلبات", "Views", "Other"])).toEqual({ 0: "post", 1: "views", 2: "orders", 3: "", 4: "" });
  });
  it("matches posts by id, title, or caption start; ambiguous gives null", () => {
    expect(matchPost("p2", posts)).toBe("p2");
    expect(matchPost("fake launch", posts)).toBe("p1");
    expect(matchPost("Another fake", posts)).toBe("p2");
    expect(matchPost("nothing", posts)).toBeNull();
    expect(matchPost("Dup", [{ id: "a", title: "Dup", caption: "" }, { id: "b", title: "Dup", caption: "" }])).toBeNull();
  });
  it("builds a validated preview", () => {
    const csv = parseCsv("Title,Views,Chats\nFake Launch,1000,5\nSecond Fake,abc,2\nUnknown,1,1\nFake Launch,,");
    const pv = buildImport(csv, { 0: "post", 1: "views", 2: "chats" }, posts);
    expect(pv.mappingError).toBeNull();
    expect(pv.rows.map((r) => r.problem)).toEqual([null, "badNumber", "noMatch", "noNumbers"]);
    expect(pv.ok).toHaveLength(1);
    expect(pv.ok[0]).toMatchObject({ postId: "p1", line: 2, values: { views: 1000, chats: 5 } });
  });
  it("rejects bad mappings", () => {
    const csv = [["a", "b"], ["1", "2"]];
    expect(buildImport(csv, { 0: "views", 1: "chats" }, posts).mappingError).toBe("noPostColumn");
    expect(buildImport(csv, { 0: "post", 1: "" }, posts).mappingError).toBe("noMetricColumn");
    expect(buildImport(csv, { 0: "views", 1: "views" }, posts).mappingError).toBe("duplicate");
  });
});

describe("ranking and trend", () => {
  const ps = ["a", "b", "c", "d", "e"].map((id, i) => ({ id, created_at: `2026-01-0${i + 1}T10:00:00Z` }));
  const metrics = [{ post_id: "a", chats: 1 }, { post_id: "b", chats: 5 }, { post_id: "c", chats: 3 }, { post_id: "d", chats: 9 }];
  const scores = postScores(ps, metrics);
  it("top/bottom never overlap and skip unmeasured posts", () => {
    const { top, bottom } = topBottom(ps, scores, 3);
    expect(top.map((p) => p.id)).toEqual(["d", "b"]);
    expect(bottom.map((p) => p.id)).toEqual(["a", "c"]);
    expect(topBottom(ps.slice(0, 1), scores)).toEqual({ top: [], bottom: [] });
  });
  it("weeks start on Monday", () => {
    expect(weekStart("2026-01-05T09:00:00Z")).toBe("2026-01-05");
    expect(weekStart("2026-01-11T23:00:00Z")).toBe("2026-01-05");
    expect(weekStart("junk")).toBeNull();
  });
  it("sums per week, oldest first", () => {
    // Jan 1 (Thu) is in week of Dec 29; Jan 2 same; Jan 3 same; Jan 4 (Sun) same; Jan 5 (Mon) next week
    expect(weeklyTrend(ps, scores)).toEqual([{ week: "2025-12-29", score: 5 + 25 + 15 + 45, posts: 4 }]);
  });
  it("sparkline points", () => {
    expect(sparkPoints([])).toBe("");
    expect(sparkPoints([5])).toBe("80.0,20.0");
    expect(sparkPoints([1, 3], 100, 20, 0)).toBe("0.0,20.0 100.0,0.0");
  });
});
