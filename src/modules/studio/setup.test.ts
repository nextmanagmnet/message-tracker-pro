import { describe, expect, it } from "vitest";
import { addCompetitor, emptySetup, normalizeHandle, stepValid } from "./setup";

describe("normalizeHandle", () => {
  it("cleans handles and urls", () => {
    expect(normalizeHandle(" @Shop.Name ")).toBe("shop.name");
    expect(normalizeHandle("https://www.instagram.com/shop_1/?hl=en")).toBe("shop_1");
    expect(normalizeHandle("bad handle!")).toBe("");
    expect(normalizeHandle("")).toBe("");
  });
});

describe("addCompetitor", () => {
  it("rejects invalid, duplicate and more than 5", () => {
    let l: string[] = [];
    expect(addCompetitor(l, "??").error).toBe("invalid");
    l = addCompetitor(l, "@a").list;
    expect(addCompetitor(l, "A").error).toBe("duplicate");
    for (const h of ["b", "c", "d", "e"]) l = addCompetitor(l, h).list;
    expect(l).toHaveLength(5);
    expect(addCompetitor(l, "f")).toEqual({ list: l, error: "max" });
  });
});

describe("stepValid", () => {
  const biz = { ...emptySetup, name: "TEST", category: "food", description: "x" };
  it("requires business fields", () => {
    expect(stepValid("business", emptySetup)).toBe(false);
    expect(stepValid("business", biz)).toBe(true);
    expect(stepValid("business", { ...biz, instagram: "no way!" })).toBe(false);
  });
  it("requires brand details per mode", () => {
    expect(stepValid("brand", biz)).toBe(false);
    expect(stepValid("brand", { ...biz, mode: "keep", tone: "bold" })).toBe(false);
    expect(stepValid("brand", { ...biz, mode: "keep", tone: "bold", logoPath: "a/b.png" })).toBe(true);
    expect(stepValid("brand", { ...biz, mode: "guideline", guidelinePath: "a/g.pdf" })).toBe(true);
    expect(stepValid("brand", { ...biz, mode: "make", vibe: " " })).toBe(false);
  });
  it("competitors are optional", () => expect(stepValid("competitors", emptySetup)).toBe(true));
});
