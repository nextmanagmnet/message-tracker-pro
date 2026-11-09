import { describe, expect, it } from "vitest";
import { dayBound, downloadName, groupCards, isVideo, matches, mergePages, nextCursor, emptyFilters, type Asset } from "./library";

const mk = (id: string, o: Partial<Asset> = {}): Asset => ({
  id, job_id: null, kind: "image", storage_path: `a/${id}.png`, meta: {}, approved: false, created_at: "2026-11-01T10:00:00.000Z", ...o,
});

describe("groupCards", () => {
  it("groups carousel slides by job, orders slides, leaves others alone", () => {
    const list = [
      mk("s2", { kind: "carousel", job_id: "j1", meta: { slide: 2 }, approved: true }),
      mk("img", { created_at: "2026-11-03T10:00:00.000Z" }),
      mk("s1", { kind: "carousel", job_id: "j1", meta: { slide: 1 }, approved: true }),
      mk("v", { kind: "video", job_id: "j1", created_at: "2026-10-01T10:00:00.000Z" }),
    ];
    const cards = groupCards(list);
    expect(cards.map((c) => c.key)).toEqual(["img", "job:j1", "v"]);
    expect(cards[1].assets.map((a) => a.id)).toEqual(["s1", "s2"]);
    expect(cards[1].approved).toBe(true);
  });
  it("is unapproved if any slide is", () => {
    const c = groupCards([mk("a", { kind: "carousel", job_id: "j" }), mk("b", { kind: "carousel", job_id: "j", approved: true })]);
    expect(c[0].approved).toBe(false);
  });
});

describe("matches", () => {
  const a = mk("x", { approved: true });
  it("filters kind and approval", () => {
    expect(matches(a, emptyFilters)).toBe(true);
    expect(matches(a, { ...emptyFilters, kind: "video" })).toBe(false);
    expect(matches(a, { ...emptyFilters, approved: "no" })).toBe(false);
    expect(matches(a, { ...emptyFilters, approved: "yes" })).toBe(true);
  });
  it("date range is inclusive of the end day", () => {
    expect(matches(a, { ...emptyFilters, from: "2026-11-01", to: "2026-11-01" })).toBe(true);
    expect(matches(a, { ...emptyFilters, from: "2026-11-03" })).toBe(false);
    expect(matches(a, { ...emptyFilters, to: "2026-10-30" })).toBe(false);
  });
  it("ignores bad dates", () => {
    expect(dayBound("nope")).toBeNull();
    expect(matches(a, { ...emptyFilters, from: "garbage" })).toBe(true);
  });
});

describe("pagination", () => {
  it("cursor only when page is full", () => {
    const p = [mk("a"), mk("b", { created_at: "2026-10-31T00:00:00.000Z" })];
    expect(nextCursor(p, 2)).toBe("2026-10-31T00:00:00.000Z");
    expect(nextCursor(p, 3)).toBeNull();
  });
  it("merge dedupes and sorts newest first", () => {
    const m = mergePages([mk("a")], [mk("a"), mk("b", { created_at: "2026-11-02T00:00:00.000Z" })]);
    expect(m.map((x) => x.id)).toEqual(["b", "a"]);
  });
});

describe("downloadName / isVideo", () => {
  it("builds a safe name", () => {
    expect(downloadName(mk("ab12-cd34-ef"))).toBe("image-2026-11-01-ab12cd.png");
    expect(downloadName(mk("zz", { storage_path: "noext" }), 2)).toBe("image-2026-11-01-zz-slide2.bin");
  });
  it("detects video", () => {
    expect(isVideo(mk("v", { kind: "ugc" }))).toBe(true);
    expect(isVideo(mk("v", { storage_path: "x/y.MP4" }))).toBe(true);
    expect(isVideo(mk("i"))).toBe(false);
  });
});
