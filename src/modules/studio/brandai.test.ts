import { describe, expect, it } from "vitest";
import { emptySetup } from "./setup";
import { directionPatch, draftFromGuideline, guidelinePatch, withBrandFonts } from "./brandai";

describe("brandai module", () => {
  it("keeps setup answers and the brand block together", () => {
    const row = { fonts: { setup: { category: "food" } } };
    const out = withBrandFonts({ brand: { heading: "Cairo", dos: ["a"] } }, row, { body: "Inter" });
    expect(out.fonts).toEqual({ setup: { category: "food" }, brand: { heading: "Cairo", dos: ["a"], body: "Inter" } });
    expect(withBrandFonts(null, row).fonts).toEqual({ setup: { category: "food" } });
  });
  it("direction patch sets colors, tone and fonts", () => {
    const { patch, extras } = directionPatch({
      name: "x", palette: { colors: ["#ffffff", "#000000", "#111111", "#222222"], text: "#000000" },
      fonts: { heading: "Cairo", body: "Inter" }, tone: "Warm", headlines: ["a", "b", "c"],
    });
    expect(patch.tone).toBe("Warm");
    expect(patch.colors).toHaveLength(4);
    expect(extras).toEqual({ heading: "Cairo", body: "Inter" });
  });
  it("guideline null fields do not overwrite the brand", () => {
    const d = draftFromGuideline({ colors: [], fonts: { heading: null, body: null }, tone: null, dos: [], donts: [] });
    const { patch, extras } = guidelinePatch(d, { ...emptySetup, tone: "bold", colors: ["#123456"] });
    expect(patch).toEqual({ colors: ["#123456"], tone: "bold" });
    expect(extras).toEqual({ dos: [], donts: [] });
  });
});
