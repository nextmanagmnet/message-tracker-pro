import { describe, expect, it } from "vitest";
import { diffKeys, flattenKeys, looksUntranslated } from "./i18nKeys";

describe("i18nKeys", () => {
  it("flattens nested objects to dotted leaf keys", () => {
    expect(flattenKeys({ a: { b: "x", c: { d: "y" } }, e: "z" })).toEqual({
      "a.b": "x",
      "a.c.d": "y",
      e: "z",
    });
    expect(flattenKeys({})).toEqual({});
    expect(flattenKeys({ list: ["a", "b"] })).toEqual({ list: ["a", "b"] });
  });

  it("diffs missing and extra keys", () => {
    expect(diffKeys({ a: "1", b: { c: "2", d: "3" } }, { a: "1", b: { c: "2" }, z: "9" })).toEqual({
      missing: ["b.d"],
      extra: ["z"],
    });
    expect(diffKeys({ a: "1" }, { a: "x" })).toEqual({ missing: [], extra: [] });
    // Arabic-only plural forms are allowed when en has <base>_other
    expect(
      diffKeys({ n_one: "1", n_other: "n" }, { n_one: "", n_other: "", n_zero: "", n_two: "", n_few: "", n_many: "", m_few: "" }),
    ).toEqual({ missing: [], extra: ["m_few"] });
  });

  it("flags empty or copied long English values", () => {
    expect(looksUntranslated("Hi", "")).toBe(true);
    expect(looksUntranslated("", "")).toBe(false);
    expect(looksUntranslated("Save your weekly posts to the calendar", "Save your weekly posts to the calendar")).toBe(true);
    expect(looksUntranslated("WhatsApp", "WhatsApp")).toBe(false);
    expect(looksUntranslated("Save your weekly posts now please", "احفظ منشوراتك")).toBe(false);
    expect(looksUntranslated("Use {{count}} credits", "Use {{count}} credits")).toBe(false);
  });
});
