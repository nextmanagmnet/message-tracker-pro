import { describe, expect, it } from "vitest";
import { buildStrategyPrompt, parseStrategy } from "./strategy";

const good = {
  goals: ["g1"],
  audience: "fake audience",
  themes: ["t1", "t2", "t3"],
  postingRhythm: "3 per week",
  calendar: [1, 2, 3, 4].map((week) => ({ week, day: "Mon", theme: "t1", format: "post", idea: "fake idea" })),
};

describe("strategy", () => {
  it("builds an Arabic-first prompt with the inputs", () => {
    const { system, user } = buildStrategyPrompt({ name: "Test Brand" }, "sells fake things", ["Rival A"], "ar");
    expect(system).toContain("Arabic");
    expect(user).toContain("Test Brand");
    expect(user).toContain("Rival A");
  });
  it("accepts a valid strategy", () => {
    expect(parseStrategy(JSON.stringify(good)).themes).toHaveLength(3);
  });
  it("rejects malformed output readably", () => {
    expect(() => parseStrategy("nope")).toThrow(/not valid JSON/);
    expect(() => parseStrategy(JSON.stringify({ ...good, themes: ["a", "b"] }))).toThrow(/themes/);
    expect(() => parseStrategy(JSON.stringify({ ...good, calendar: good.calendar.slice(0, 3) }))).toThrow(/calendar/);
    expect(() => parseStrategy(JSON.stringify({ ...good, audience: "" }))).toThrow(/audience/);
  });
});
