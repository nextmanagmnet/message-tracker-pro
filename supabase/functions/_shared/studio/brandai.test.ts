import { describe, expect, it } from "vitest";
import {
  ALLOWED_FONTS, buildDirectionsPrompt, buildUserContent, contrastRatio, guidelineMediaType,
  isHex, parseDirections, parseGuideline, readableText,
} from "./brandai";

const dir = (over: Record<string, unknown> = {}) => ({
  name: "Warm and friendly",
  colors: ["#fff8f0", "#e07a5f", "#3d405b", "#81b29a"],
  text: "#3d405b",
  headingFont: "Cairo",
  bodyFont: "Inter",
  tone: "Friendly and simple.",
  headlines: ["One", "Two", "Three"],
  ...over,
});
const raw = (ds: unknown[]) => JSON.stringify({ directions: ds });

describe("contrast", () => {
  it("matches WCAG reference values", () => {
    expect(contrastRatio("#000000", "#ffffff")).toBeCloseTo(21, 1);
    expect(contrastRatio("#ffffff", "#ffffff")).toBeCloseTo(1, 5);
    expect(contrastRatio("#777777", "#ffffff")).toBeCloseTo(4.48, 1);
  });
  it("repairs unreadable text", () => {
    expect(readableText("#ffffff", "#eeeeee")).toBe("#111111");
    expect(readableText("#101010", "nope")).toBe("#ffffff");
    expect(readableText("#ffffff", "#222222")).toBe("#222222");
  });
  it("validates hex", () => {
    expect(isHex("#abcdef")).toBe(true);
    expect(isHex("#abc")).toBe(false);
    expect(isHex(5)).toBe(false);
  });
});

describe("parseDirections", () => {
  const three = [dir(), dir({ name: "B" }), dir({ name: "C" })];
  it("accepts 3 valid directions and fixes text contrast", () => {
    const out = parseDirections(raw([dir({ text: "#fffaf0" }), dir(), dir()]));
    expect(out).toHaveLength(3);
    expect(contrastRatio(out[0].palette.colors[0], out[0].palette.text)).toBeGreaterThanOrEqual(4.5);
  });
  it("needs exactly 3", () => {
    expect(() => parseDirections(raw(three.slice(0, 2)))).toThrow();
    expect(() => parseDirections(raw([...three, dir()]))).toThrow();
  });
  it("rejects bad hex, wrong palette size, fonts outside the allow-list", () => {
    expect(() => parseDirections(raw([dir({ colors: ["red", "#111111", "#222222", "#333333"] }), dir(), dir()]))).toThrow();
    expect(() => parseDirections(raw([dir({ colors: ["#111111", "#222222", "#333333"] }), dir(), dir()]))).toThrow();
    expect(() => parseDirections(raw([dir({ headingFont: "Comic Sans" }), dir(), dir()]))).toThrow();
  });
  it("rejects incomplete content and non-json", () => {
    expect(() => parseDirections(raw([dir({ headlines: ["a", "b"] }), dir(), dir()]))).toThrow();
    expect(() => parseDirections(raw([dir({ name: " " }), dir(), dir()]))).toThrow();
    expect(() => parseDirections("nope")).toThrow();
  });
  it("prompt lists the allowed fonts and forbids company names", () => {
    const p = buildDirectionsPrompt({ category: "food", description: "A test bakery", vibe: "cosy", language: "ar" });
    for (const f of ALLOWED_FONTS) expect(p.system).toContain(f);
    expect(p.system).toContain("NEVER a company name");
    expect(p.user).toContain("cosy");
  });
});

describe("parseGuideline", () => {
  it("keeps unknowns null and drops bad colours", () => {
    const g = parseGuideline(JSON.stringify({ colors: ["#ABCDEF", "#abcdef", "blue", "#12"], headingFont: null, bodyFont: " ", tone: null, dos: ["a", "", 4], donts: [] }));
    expect(g).toEqual({ colors: ["#abcdef"], fonts: { heading: null, body: null }, tone: null, dos: ["a"], donts: [] });
  });
  it("tolerates missing fields", () => {
    expect(parseGuideline("{}")).toEqual({ colors: [], fonts: { heading: null, body: null }, tone: null, dos: [], donts: [] });
    expect(() => parseGuideline("[]")).toThrow();
  });
});

describe("guideline path and content", () => {
  const a = "11111111-1111-1111-1111-111111111111";
  it("only accepts supported files under the agency folder", () => {
    expect(guidelineMediaType(a, `${a}/b/guideline-1.PDF`)).toBe("application/pdf");
    expect(guidelineMediaType(a, `${a}/b/x.jpg`)).toBe("image/jpeg");
    expect(guidelineMediaType(a, `22222222/b/x.pdf`)).toBeNull();
    expect(guidelineMediaType(a, `${a}/../x.pdf`)).toBeNull();
    expect(guidelineMediaType(a, `${a}/b/x.exe`)).toBeNull();
    expect(guidelineMediaType(a, 5)).toBeNull();
  });
  it("buildUserContent is unchanged without an attachment (backward compatible)", () => {
    expect(buildUserContent("hi")).toBe("hi");
  });
  it("puts a document or image block before the text", () => {
    const pdf = buildUserContent("hi", { mediaType: "application/pdf", base64: "QQ==" }) as { type: string }[];
    expect(pdf.map((b) => b.type)).toEqual(["document", "text"]);
    const img = buildUserContent("hi", { mediaType: "image/png", base64: "QQ==" }) as { type: string }[];
    expect(img.map((b) => b.type)).toEqual(["image", "text"]);
  });
});
