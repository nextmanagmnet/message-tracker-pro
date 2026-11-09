import { describe, expect, it } from "vitest";
import { buildStoryboardPrompt, DEFAULT_EDITING_STYLE, parseEditingStyle, parseStoryboard } from "./video";
import { NO_TEXT_RULE } from "./providers";

const scene = (over: Record<string, unknown> = {}) => ({
  durationSec: 5,
  visualPrompt: "fake cafe counter, warm light",
  textLines: ["قهوتنا طازجة"],
  voiceover: "تعالوا جربوا قهوتنا",
  transition: "fade",
  ...over,
});
const good = { title: "عرض تجريبي", scenes: [scene(), scene({ transition: "cut" })] };

describe("storyboard", () => {
  it("builds a prompt that forbids text in pictures and names the language", () => {
    const { system, user } = buildStoryboardPrompt({ name: "Test Brand", tone: "friendly" }, "fake brief", 20, "ar");
    expect(system).toMatch(/NOT ask for any text/);
    expect(system).toContain("Arabic");
    expect(user).toContain("Test Brand");
    expect(user).toContain("fake brief");
  });
  it("accepts a valid storyboard, sums duration and appends the no-text rule", () => {
    const sb = parseStoryboard(JSON.stringify(good));
    expect(sb.totalSec).toBe(10);
    expect(sb.scenes[0].visualPrompt).toContain(NO_TEXT_RULE);
  });
  it("rejects bad counts, durations, text and transitions", () => {
    const p = (o: unknown) => () => parseStoryboard(JSON.stringify(o));
    expect(p({ ...good, scenes: [scene()] })).toThrow(/scenes/);
    expect(p({ ...good, scenes: Array(9).fill(scene({ durationSec: 3 })) })).toThrow(/scenes/);
    expect(p({ ...good, scenes: [scene({ durationSec: 1 }), scene({ durationSec: 2 })] })).toThrow(/total length/);
    expect(p({ ...good, scenes: [scene({ durationSec: 30 }), scene({ durationSec: 31 })] })).toThrow(/total length/);
    expect(p({ ...good, scenes: [scene({ textLines: ["x".repeat(61)] }), scene()] })).toThrow(/textLines/);
    expect(p({ ...good, scenes: [scene({ textLines: ["a", "b", "c", "d"] }), scene()] })).toThrow(/textLines/);
    expect(p({ ...good, scenes: [scene({ transition: "wipe" }), scene()] })).toThrow(/transition/);
    expect(p({ ...good, title: "" })).toThrow(/title/);
    expect(() => parseStoryboard("nope")).toThrow(/not valid JSON/);
  });
});

describe("editing style", () => {
  it("returns defaults for empty input and fills partial input", () => {
    expect(parseEditingStyle(null)).toEqual(DEFAULT_EDITING_STYLE);
    const s = parseEditingStyle('{"cutPace":"fast","caption":{"position":"top"}}');
    expect(s.cutPace).toBe("fast");
    expect(s.caption.position).toBe("top");
    expect(s.caption.size).toBe("medium");
    expect(s.aspect).toBe("9:16");
  });
  it("does not mutate the defaults", () => {
    parseEditingStyle({}).caption.color = "#000000";
    expect(DEFAULT_EDITING_STYLE.caption.color).toBe("#ffffff");
  });
  it("rejects unknown values", () => {
    expect(() => parseEditingStyle({ cutPace: "warp" })).toThrow(/cutPace/);
    expect(() => parseEditingStyle({ caption: { color: "red" } })).toThrow(/color/);
    expect(() => parseEditingStyle({ intro: { durationSec: 99 } })).toThrow(/intro/);
    expect(() => parseEditingStyle("{bad")).toThrow(/JSON/);
    expect(() => parseEditingStyle([])).toThrow(/object/);
  });
});
