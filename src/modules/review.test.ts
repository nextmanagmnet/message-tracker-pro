import { describe, expect, it } from "vitest";
import { estimateHours, filterQueue, inSample, nextId, orderQueue, parsePct, slaLabel, stableHash } from "./review";

describe("review logic", () => {
  it("hash is stable", () => expect(stableHash("TEST-1")).toBe(stableHash("TEST-1")));
  it("sample edges", () => {
    expect(inSample("a", 0)).toBe(false);
    expect(inSample("a", 100)).toBe(true);
  });
  it("sample is roughly pct", () => {
    let n = 0;
    for (let i = 0; i < 2000; i++) if (inSample(`TEST-${i}`, 10)) n++;
    expect(n).toBeGreaterThan(120);
    expect(n).toBeLessThan(280);
  });
  it("orders oldest first without mutating", () => {
    const rows = [
      { id: "b", created_at: "2026-01-02T00:00:00Z" },
      { id: "a", created_at: "2026-01-01T00:00:00Z" },
    ];
    expect(orderQueue(rows).map((r) => r.id)).toEqual(["a", "b"]);
    expect(rows[0].id).toBe("b");
  });
  it("sla labels", () => {
    const now = Date.parse("2026-01-10T12:00:00Z");
    expect(slaLabel("2026-01-10T11:59:50Z", now).key).toBe("justNow");
    expect(slaLabel("2026-01-10T11:30:00Z", now)).toMatchObject({ key: "minutes", n: 30 });
    expect(slaLabel("2026-01-10T00:00:00Z", now)).toMatchObject({ key: "hours", n: 12, late: false });
    expect(slaLabel("2026-01-09T06:00:00Z", now)).toMatchObject({ key: "hours", late: true });
    expect(slaLabel("2026-01-05T12:00:00Z", now)).toMatchObject({ key: "days", n: 5 });
  });
  it("filters by kind", () => {
    const items = [
      { id: "a", kind: "premium" as const },
      { id: "b", kind: "sample" as const },
    ];
    expect(filterQueue(items, "all")).toHaveLength(2);
    expect(filterQueue(items, "premium").map((x) => x.id)).toEqual(["a"]);
    expect(filterQueue(items, "sample").map((x) => x.id)).toEqual(["b"]);
  });
  it("next item after a decision", () => {
    expect(nextId(["a", "b", "c"], "b")).toBe("c");
    expect(nextId(["a", "b", "c"], "c")).toBe("b");
    expect(nextId(["a"], "a")).toBeNull();
    expect(nextId(["a", "b"], "x")).toBe("a");
    expect(nextId([], "x")).toBeNull();
  });
  it("parses sample percent", () => {
    expect(parsePct("0")).toBe(0);
    expect(parsePct(" 100 ")).toBe(100);
    expect(parsePct("101")).toBeNull();
    expect(parsePct("-1")).toBeNull();
    expect(parsePct("5.5")).toBeNull();
    expect(parsePct("")).toBeNull();
  });
  it("estimates hours", () => {
    expect(estimateHours(0)).toBe(0);
    expect(estimateHours(30)).toBe(2.5);
  });
});
