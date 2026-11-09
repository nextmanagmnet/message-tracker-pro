import { describe, expect, it } from "vitest";
import {
  buildSrt, burnSubtitlesCmd, concatXfadeCmd, escapeFilterValue, loudnormCmd, reframeCmd, safePath, silenceTrimCmd, srtTime, trimCmd,
} from "./ffmpeg";

describe("ffmpeg builders", () => {
  it("keeps every argument a separate item and never builds a shell string", () => {
    const argv = trimCmd("in put.mp4", "out; rm -rf x.mp4", 1.5, 4);
    expect(argv[0]).toBe("ffmpeg");
    expect(argv).toContain("in put.mp4");
    expect(argv).toContain("out; rm -rf x.mp4");
    expect(argv[argv.indexOf("-ss") + 1]).toBe("1.5");
    expect(argv[argv.indexOf("-t") + 1]).toBe("4");
  });
  it("rejects control characters, empty and option-looking paths", () => {
    for (const bad of ["a\nb.mp4", "a\0b", "", "-evil.mp4", "a\u007f"]) expect(() => safePath(bad)).toThrow();
    expect(() => trimCmd("ok.mp4", "x\ry.mp4", 0, 1)).toThrow(/control/);
    expect(() => loudnormCmd("-i", "o.mp4")).toThrow(/start with/);
  });
  it("rejects bad numbers", () => {
    expect(() => trimCmd("a.mp4", "b.mp4", -1, 2)).toThrow();
    expect(() => trimCmd("a.mp4", "b.mp4", 0, NaN)).toThrow();
    expect(() => silenceTrimCmd("a.mp4", "b.mp4", { thresholdDb: 5 })).toThrow();
  });
  it("builds the silence, reframe and loudness filters", () => {
    const s = silenceTrimCmd("a.mp4", "b.mp4", { thresholdDb: -40, minSilenceSec: 0.5 });
    expect(s[s.indexOf("-af") + 1]).toContain("start_threshold=-40dB");
    expect(s[s.indexOf("-af") + 1]).toContain("stop_duration=0.5");
    const r = reframeCmd("a.mp4", "b.mp4");
    const g = r[r.indexOf("-filter_complex") + 1];
    expect(g).toContain("scale=1080:1920:force_original_aspect_ratio=increase");
    expect(g).toContain("boxblur");
    expect(g).toContain("overlay=(W-w)/2:(H-h)/2");
    expect(loudnormCmd("a.mp4", "b.mp4").join(" ")).toContain("loudnorm=I=-16:TP=-1.5:LRA=11");
  });
});

describe("subtitles", () => {
  it("formats timestamps", () => {
    expect(srtTime(0)).toBe("00:00:00,000");
    expect(srtTime(61.5)).toBe("00:01:01,500");
    expect(srtTime(3723.0009)).toBe("01:02:03,001");
    expect(() => srtTime(-1)).toThrow();
  });
  it("builds SRT with RTL marks on Arabic lines only, and cleans dangerous text", () => {
    const srt = buildSrt([
      { startSec: 0, endSec: 2, text: "مرحبا بكم 2026" },
      { startSec: 2, endSec: 4, text: "Hello\n\nworld --> x\u0001" },
    ]);
    const blocks = srt.split("\n\n");
    expect(blocks[0]).toBe("1\n00:00:00,000 --> 00:00:02,000\n\u200fمرحبا بكم 2026\n".replace(/\n$/, ""));
    expect(blocks[1]).toContain("Hello\nworld -> x");
    expect(blocks[1]).not.toContain("\u200f");
    expect(blocks[1]).not.toContain("\u0001");
  });
  it("rejects empty or backwards cues", () => {
    expect(() => buildSrt([{ startSec: 2, endSec: 2, text: "a" }])).toThrow(/after/);
    expect(() => buildSrt([{ startSec: 0, endSec: 1, text: " \n " }])).toThrow(/no text/);
  });
  it("escapes the subtitle path in the filter and keeps it one argument", () => {
    expect(escapeFilterValue("C:\\a'b,c.srt")).toBe("C\\:\\\\a\\'b\\,c.srt");
    const argv = burnSubtitlesCmd("in.mp4", "sub's, [x].srt", "out.mp4", { fontName: "Cairo;evil" });
    const vf = argv[argv.indexOf("-vf") + 1];
    expect(vf).toContain("filename=sub\\'s\\, \\[x\\].srt");
    expect(vf).toContain("FontName\\=Cairoevil"); // "=" is escaped inside the filter value
  });
});

describe("concat with xfade", () => {
  it("computes cumulative offsets and maps audio", () => {
    const argv = concatXfadeCmd(
      [{ path: "a.mp4", durationSec: 5 }, { path: "b.mp4", durationSec: 4, transition: "slide" }, { path: "c.mp4", durationSec: 3, transition: "cut" }],
      "out.mp4",
      { fadeSec: 0.5 },
    );
    const g = argv[argv.indexOf("-filter_complex") + 1];
    expect(g).toContain("[0:v][1:v]xfade=transition=slideleft:duration=0.5:offset=4.5[v1]");
    expect(g).toContain("[v1][2:v]xfade=transition=fade:duration=0.04:offset=8.46[v]");
    expect(g).toContain("[0:a][1:a]acrossfade=d=0.5[a1]");
    expect(argv.filter((x) => x === "-i")).toHaveLength(3);
    expect(argv).toContain("[a]");
  });
  it("supports silent clips, a single clip, and rejects too-short clips", () => {
    const silent = concatXfadeCmd([{ path: "a.mp4", durationSec: 3 }, { path: "b.mp4", durationSec: 3 }], "o.mp4", { audio: false });
    expect(silent).not.toContain("[a]");
    expect(concatXfadeCmd([{ path: "a.mp4", durationSec: 3 }], "o.mp4")).toContain("copy");
    expect(() => concatXfadeCmd([{ path: "a.mp4", durationSec: 0.6 }, { path: "b.mp4", durationSec: 3 }], "o.mp4")).toThrow(/too short/);
    expect(() => concatXfadeCmd([], "o.mp4")).toThrow();
    expect(() => concatXfadeCmd([{ path: "a\n.mp4", durationSec: 3 }, { path: "b.mp4", durationSec: 3 }], "o.mp4")).toThrow(/control/);
  });
});
