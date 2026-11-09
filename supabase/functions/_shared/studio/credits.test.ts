import { describe, expect, it } from "vitest";
import { canAfford, costFor, wouldExceedCap } from "./credits";

const table = [
  { kind: "test-kind", quality: "fast", credits: 3 },
  { kind: "test-kind", quality: "best", credits: 7 },
];

describe("studio credits", () => {
  it("looks up cost, null when unknown", () => {
    expect(costFor("test-kind", "best", table)).toBe(7);
    expect(costFor("test-kind", "nope", table)).toBeNull();
  });
  it("checks the daily cap", () => {
    expect(wouldExceedCap(95, 5, 100)).toBe(false);
    expect(wouldExceedCap(96, 5, 100)).toBe(true);
    expect(wouldExceedCap(1000, 5, null)).toBe(false);
  });
  it("checks balance", () => {
    expect(canAfford(5, 5)).toBe(true);
    expect(canAfford(4, 5)).toBe(false);
  });
});
