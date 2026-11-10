import { describe, expect, it } from "vitest";
import {
  addDays, allowedMoves, captionForPaste, isReadyToPost, fromLocalInput, monthGrid, parseHashtags, postsByDay, progress, shiftMonth, shiftWeek,
  toLocalInput, weekStartOf,
} from "./week";

describe("week math", () => {
  it("finds Monday", () => {
    expect(weekStartOf("2026-11-09")).toBe("2026-11-09"); // Monday
    expect(weekStartOf("2026-11-15")).toBe("2026-11-09"); // Sunday
    expect(weekStartOf(new Date(2026, 10, 11))).toBe("2026-11-09");
  });
  it("shifts across month/year", () => {
    expect(shiftWeek("2026-12-28", 1)).toBe("2027-01-04");
    expect(addDays("2026-03-01", -1)).toBe("2026-02-28");
    expect(shiftMonth(2026, 11, 1)).toEqual({ year: 2027, month: 0 });
  });
});

describe("monthGrid", () => {
  it("is Monday-first with full rows", () => {
    const g = monthGrid(2026, 10); // Nov 2026 starts on a Sunday
    expect(g.every((r) => r.length === 7)).toBe(true);
    expect(g[0][0].iso).toBe("2026-10-26");
    expect(g[0][6]).toMatchObject({ iso: "2026-11-01", inMonth: true });
    expect(g.flat().filter((c) => c.inMonth)).toHaveLength(30);
    expect(g.flat().at(-1)!.iso).toBe("2026-12-06");
  });
});

describe("posts", () => {
  it("groups by scheduled day, else week start", () => {
    const by = postsByDay([
      { scheduled_for: null, week_start: "2026-11-09" },
      { scheduled_for: new Date(2026, 10, 12, 10).toISOString(), week_start: "2026-11-09" },
    ]);
    expect(Object.keys(by).sort()).toEqual(["2026-11-09", "2026-11-12"]);
  });
  it("counts progress without skipped", () => {
    expect(progress([{ status: "approved" }, { status: "draft" }, { status: "skipped" }, { status: "posted" }]))
      .toEqual({ approved: 2, total: 3, skipped: 1 });
  });
  it("limits status moves", () => {
    expect(allowedMoves("draft")).toEqual(["approved", "skipped"]);
    expect(allowedMoves("posted")).toEqual([]);
  });
  it("round-trips datetime-local", () => {
    const iso = new Date(2026, 10, 12, 18, 30).toISOString();
    expect(toLocalInput(iso)).toBe("2026-11-12T18:30");
    expect(fromLocalInput("2026-11-12T18:30")).toBe(iso);
    expect(fromLocalInput("")).toBeNull();
  });
  it("parses hashtags", () => {
    expect(parseHashtags("#قهوة, عروض ##جديد")).toEqual(["#قهوة", "#عروض", "#جديد"]);
  });
  it("ready to post only when approved or scheduled", () => {
    expect(isReadyToPost("approved")).toBe(true);
    expect(isReadyToPost("scheduled")).toBe(true);
    expect(isReadyToPost("draft")).toBe(false);
  });
  it("joins caption and hashtags for pasting", () => {
    expect(captionForPaste({ caption: " مرحبا ", hashtags: ["#a", "#b"] })).toBe("مرحبا\n\n#a #b");
    expect(captionForPaste({ caption: null, hashtags: ["#a"] })).toBe("#a");
    expect(captionForPaste({ caption: "hi", hashtags: null })).toBe("hi");
  });
});
