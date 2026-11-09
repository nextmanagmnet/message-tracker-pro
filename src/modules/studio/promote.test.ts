import { describe, expect, it } from "vitest";
import { audienceErrors, canLaunchDirectly, defaultAudience, parseCities, reachRange, totalSpend, validBudget, validDays } from "./promote";

describe("promote", () => {
  it("validates budget and days", () => {
    expect(validBudget(0)).toBe(false);
    expect(validBudget(1001)).toBe(false);
    expect(validBudget(5.5)).toBe(true);
    expect(validDays(0)).toBe(false);
    expect(validDays(91)).toBe(false);
    expect(validDays(2.5)).toBe(false);
    expect(validDays(7)).toBe(true);
  });
  it("computes total", () => {
    expect(totalSpend(10.1, 3)).toBe(30.3);
    expect(totalSpend(0, 3)).toBeNaN();
  });
  it("gives an ordered rough range", () => {
    const r = reachRange(10, 7, "awareness")!;
    expect(r.low).toBeLessThan(r.high);
    expect(reachRange(0, 7, "traffic")).toBeNull();
    expect(reachRange(1, 1, "messages")!.bucket).toBe("small");
  });
  it("validates audience", () => {
    expect(audienceErrors({ ...defaultAudience, country: "LB" })).toEqual([]);
    expect(audienceErrors(defaultAudience)).toEqual(["country"]);
    expect(audienceErrors({ ...defaultAudience, country: "LB", age_min: 50, age_max: 20 })).toContain("age");
  });
  it("parses cities", () => {
    expect(parseCities("A, B،C\n")).toEqual(["A", "B", "C"]);
  });
  it("direct launch only with ads module", () => {
    expect(canLaunchDirectly(["studio"])).toBe(false);
    expect(canLaunchDirectly(["studio", "ads"])).toBe(true);
  });
});
