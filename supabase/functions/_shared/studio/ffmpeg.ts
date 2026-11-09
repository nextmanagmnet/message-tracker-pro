// Pure ffmpeg command builders for Studio. They only RETURN argv arrays (first item "ffmpeg"); nothing is executed here.
// Every argument is its own array item (never a joined string), and paths are checked first.
// Rendering infrastructure (where ffmpeg runs) is not decided yet.
export type Argv = string[];

// Rejects control characters (incl. newline, NUL), empty paths, and a leading "-" (would be read as an option).
export function safePath(p: string, name = "path"): string {
  if (typeof p !== "string" || !p) throw new Error(`${name} is empty`);
  // deno-lint-ignore no-control-regex
  if (/[\u0000-\u001f\u007f]/.test(p)) throw new Error(`${name} contains control characters`);
  if (p.startsWith("-")) throw new Error(`${name} must not start with "-"`);
  return p;
}

const num = (n: number, name: string, min = -Infinity, max = Infinity): string => {
  if (!Number.isFinite(n) || n < min || n > max) throw new Error(`${name} is out of range`);
  return String(Math.round(n * 1000) / 1000);
};

const BASE = ["ffmpeg", "-y", "-hide_banner", "-loglevel", "error"];

export function trimCmd(input: string, output: string, startSec: number, durationSec: number): Argv {
  return [
    ...BASE, "-ss", num(startSec, "start", 0), "-i", safePath(input, "input"), "-t", num(durationSec, "duration", 0.1),
    "-c:v", "libx264", "-c:a", "aac", safePath(output, "output"),
  ];
}

// Removes silence at the start and in the middle (audio only). thresholdDb e.g. -35, minSilenceSec e.g. 0.4.
export function silenceTrimCmd(input: string, output: string, opts: { thresholdDb?: number; minSilenceSec?: number } = {}): Argv {
  const th = num(opts.thresholdDb ?? -35, "thresholdDb", -90, 0);
  const d = num(opts.minSilenceSec ?? 0.4, "minSilenceSec", 0.05, 10);
  const f = `silenceremove=start_periods=1:start_threshold=${th}dB:stop_periods=-1:stop_threshold=${th}dB:stop_duration=${d}`;
  return [...BASE, "-i", safePath(input, "input"), "-af", f, "-c:v", "copy", safePath(output, "output")];
}

// 9:16 (or any size) reframe: the clip sits fitted in the middle over a blurred, enlarged copy of itself.
export function reframeCmd(input: string, output: string, size: { width: number; height: number } = { width: 1080, height: 1920 }): Argv {
  const w = num(size.width, "width", 16, 4096);
  const h = num(size.height, "height", 16, 4096);
  const g =
    `[0:v]split=2[bg][fg];` +
    `[bg]scale=${w}:${h}:force_original_aspect_ratio=increase,crop=${w}:${h},boxblur=20:5[b];` +
    `[fg]scale=${w}:${h}:force_original_aspect_ratio=decrease[f];` +
    `[b][f]overlay=(W-w)/2:(H-h)/2,setsar=1[v]`;
  return [
    ...BASE, "-i", safePath(input, "input"), "-filter_complex", g, "-map", "[v]", "-map", "0:a?",
    "-c:v", "libx264", "-pix_fmt", "yuv420p", "-c:a", "copy", safePath(output, "output"),
  ];
}

// ---- Subtitles ----
export interface Cue {
  startSec: number;
  endSec: number;
  text: string;
}
const RLM = "‏";
const ARABIC = /[֐-ࣿיִ-﷿ﹰ-ﻼ]/;

export function srtTime(sec: number): string {
  if (!Number.isFinite(sec) || sec < 0) throw new Error("time must be zero or more");
  const total = Math.round(sec * 1000);
  const p = (n: number, l = 2) => String(n).padStart(l, "0");
  return `${p(Math.floor(total / 3600000))}:${p(Math.floor(total / 60000) % 60)}:${p(Math.floor(total / 1000) % 60)},${p(total % 1000, 3)}`;
}

// A blank line would end the cue and "-->" would confuse parsers, so both are cleaned. Lines containing Arabic get a
// leading right-to-left mark so punctuation and numbers keep their place when the player has no bidi support.
export function buildSrt(cues: Cue[]): string {
  return (
    cues
      .map((c, i) => {
        if (!(c.endSec > c.startSec)) throw new Error(`cue ${i + 1} must end after it starts`);
        const lines = c.text
          // deno-lint-ignore no-control-regex
          .replace(/[\u0000-\u0009\u000b\u000c\u000e-\u001f\u007f]/g, "")
          .replace(/-->/g, "->")
          .split(/\r?\n/)
          .map((l) => l.trim())
          .filter(Boolean)
          .map((l) => (ARABIC.test(l) ? RLM + l : l));
        if (!lines.length) throw new Error(`cue ${i + 1} has no text`);
        return `${i + 1}\n${srtTime(c.startSec)} --> ${srtTime(c.endSec)}\n${lines.join("\n")}\n`;
      })
      .join("\n")
  );
}

// Escapes a path for use inside an ffmpeg filter argument (not a shell: there is no shell).
export function escapeFilterValue(s: string): string {
  return s.replace(/[\\':,;[\]=]/g, (m) => `\\${m}`);
}

// Burns an .srt or .ass file in. fontsDir optional (the font must support Arabic, e.g. Cairo or Noto Sans Arabic).
export function burnSubtitlesCmd(
  input: string,
  subtitleFile: string,
  output: string,
  opts: { fontName?: string; fontSize?: number; marginV?: number; fontsDir?: string } = {},
): Argv {
  const font = (opts.fontName ?? "Noto Sans Arabic").replace(/[^\p{L}\p{N} _-]/gu, "");
  const style = `FontName=${font},FontSize=${num(opts.fontSize ?? 18, "fontSize", 6, 120)},MarginV=${num(opts.marginV ?? 60, "marginV", 0, 600)},Outline=2,Alignment=2`;
  let vf = `subtitles=filename=${escapeFilterValue(safePath(subtitleFile, "subtitle file"))}`;
  if (opts.fontsDir) vf += `:fontsdir=${escapeFilterValue(safePath(opts.fontsDir, "fontsDir"))}`;
  vf += `:force_style=${escapeFilterValue(style)}`;
  return [...BASE, "-i", safePath(input, "input"), "-vf", vf, "-c:v", "libx264", "-pix_fmt", "yuv420p", "-c:a", "copy", safePath(output, "output")];
}

// Single-pass loudness normalisation to social-media level.
export function loudnormCmd(input: string, output: string, opts: { lufs?: number; truePeakDb?: number; lra?: number } = {}): Argv {
  const f = `loudnorm=I=${num(opts.lufs ?? -16, "lufs", -40, -5)}:TP=${num(opts.truePeakDb ?? -1.5, "truePeakDb", -9, 0)}:LRA=${num(opts.lra ?? 11, "lra", 1, 30)}`;
  return [...BASE, "-i", safePath(input, "input"), "-af", f, "-c:v", "copy", safePath(output, "output")];
}

// ---- Concat with xfade ----
export type XfadeTransition = "cut" | "fade" | "slide" | "zoom";
const XFADE: Record<XfadeTransition, string> = { cut: "fade", fade: "fade", slide: "slideleft", zoom: "zoomin" };
const CUT_SEC = 0.04; // a "cut" is a near-instant fade (xfade needs a duration above zero)

export interface ConcatClip {
  path: string;
  durationSec: number;
  transition?: XfadeTransition; // how THIS clip enters (ignored for the first)
}

// Each clip must have video and audio and be the same size/frame rate (render the scenes to one profile first).
export function concatXfadeCmd(clips: ConcatClip[], output: string, opts: { fadeSec?: number; audio?: boolean } = {}): Argv {
  if (clips.length < 1) throw new Error("need at least one clip");
  const fade = opts.fadeSec ?? 0.5;
  const audio = opts.audio ?? true;
  const inputs = clips.flatMap((c, i) => ["-i", safePath(c.path, `clips[${i}].path`)]);
  const out = safePath(output, "output");
  if (clips.length === 1) return [...BASE, ...inputs, "-c", "copy", out];
  const xf = clips.slice(1).map((c) => ((c.transition ?? "fade") === "cut" ? CUT_SEC : fade));
  clips.forEach((c, i) => {
    num(c.durationSec, `clips[${i}].durationSec`, 0.1);
    const need = (i > 0 ? xf[i - 1] : 0) + (i < xf.length ? xf[i] : 0);
    // each clip must keep at least 0.25 s of its own footage after its transitions
    if (c.durationSec < need + 0.25) throw new Error(`clips[${i}] is too short for its transitions`);
  });
  const parts: string[] = [];
  let vPrev = "0:v";
  let aPrev = "0:a";
  let acc = clips[0].durationSec;
  for (let k = 1; k < clips.length; k++) {
    const t = clips[k].transition ?? "fade";
    const offset = acc - xf[k - 1];
    const last = k === clips.length - 1;
    const v = last ? "v" : `v${k}`;
    parts.push(`[${vPrev}][${k}:v]xfade=transition=${XFADE[t]}:duration=${num(xf[k - 1], "fade", 0.01)}:offset=${num(offset, "offset", 0)}[${v}]`);
    if (audio) {
      const a = last ? "a" : `a${k}`;
      parts.push(`[${aPrev}][${k}:a]acrossfade=d=${num(xf[k - 1], "fade", 0.01)}[${a}]`);
      aPrev = a;
    }
    vPrev = v;
    acc += clips[k].durationSec - xf[k - 1];
  }
  const maps = ["-map", "[v]", ...(audio ? ["-map", "[a]"] : [])];
  return [...BASE, ...inputs, "-filter_complex", parts.join(";"), ...maps, "-c:v", "libx264", "-pix_fmt", "yuv420p", ...(audio ? ["-c:a", "aac"] : []), out];
}
