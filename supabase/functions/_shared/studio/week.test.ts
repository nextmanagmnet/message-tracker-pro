import { describe, expect, it } from "vitest";
import { buildWeekPrompt, isIsoDate, parseWeek, weekIndexFor } from "./week";

const post = {
  title: "Fake title",
  caption: "Fake caption",
  hashtags: ["#fake", "tag two"],
  format: "image",
  headline: "Fake headline",
  cta: "Fake cta",
  prompt: "A fake scene, no text",
  day: "Mon",
};

describe("week", () => {
  it("builds a prompt that bans text in images and includes the week plan", () => {
    const strategy = {
      goals: ["g"],
      audience: "fake audience",
      themes: ["a", "b", "c"] as [string, string, string],
      postingRhythm: "3 per week",
      calendar: [{ week: 2, day: "Tue", theme: "a", format: "post", idea: "fake idea two" }],
    };
    const { system, user } = buildWeekPrompt({ name: "Test Brand" }, strategy, 2, "ar", 3);
    expect(system).toContain("Arabic");
    expect(system).toContain("exactly 3 posts");
    expect(system).toContain("NO text");
    expect(user).toContain("fake idea two");
  });
  it("works without a strategy", () => {
    expect(buildWeekPrompt({ name: "B" }, null, 1, "en", 2).user).toContain("No plan");
  });
  it("accepts a valid batch (object or bare array) and cleans hashtags", () => {
    const a = parseWeek(JSON.stringify({ posts: [post] }));
    expect(a[0].hashtags).toEqual(["fake", "tagtwo"]);
    expect(parseWeek(JSON.stringify([post]))).toHaveLength(1);
  });
  it("gives readable errors", () => {
    expect(() => parseWeek("nope")).toThrow("not valid JSON");
    expect(() => parseWeek("{}")).toThrow("no posts");
    expect(() => parseWeek(JSON.stringify([{ ...post, format: "gif" }]))).toThrow("posts[0].format");
    expect(() => parseWeek(JSON.stringify([{ ...post, caption: " " }]))).toThrow("posts[0].caption");
    expect(() => parseWeek(JSON.stringify([{ ...post, hashtags: "x" }]))).toThrow("hashtags");
  });
  it("validates dates and week index", () => {
    expect(isIsoDate("2026-11-09")).toBe(true);
    expect(isIsoDate("2026-13-09")).toBe(false);
    expect(isIsoDate("nope")).toBe(false);
    expect(weekIndexFor("2026-11-09", "2026-11-09T10:00:00Z")).toBe(1);
    expect(weekIndexFor("2026-11-23", "2026-11-09T10:00:00Z")).toBe(3);
    expect(weekIndexFor("2026-12-07", "2026-11-09T10:00:00Z")).toBe(1);
  });
});
