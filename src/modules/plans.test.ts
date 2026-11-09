import { describe, expect, it } from "vitest";
import { formatPrice, makePlanId, parsePrice, slugify } from "./plans";

describe("plans", () => {
  it("slugifies", () => {
    expect(slugify("  Starter Plan! ")).toBe("starter-plan");
    expect(slugify("الأساسية")).toBe("plan");
  });
  it("makes unique ids per module", () => {
    expect(makePlanId("studio", "Starter", [])).toBe("studio-starter");
    expect(makePlanId("studio", "Starter", ["studio-starter"])).toBe("studio-starter-2");
    expect(makePlanId("studio", "Starter", ["studio-starter", "studio-starter-2"])).toBe("studio-starter-3");
  });
  it("validates price", () => {
    expect(parsePrice("19")).toBe(19);
    expect(parsePrice("19.5")).toBe(19.5);
    expect(parsePrice("0")).toBe(0);
    for (const bad of ["", "-1", "abc", "1.234", "1e3", "999999999"]) expect(parsePrice(bad)).toBeNull();
  });
  it("formats price", () => {
    expect(formatPrice(19)).toBe("$19.00");
  });
});
