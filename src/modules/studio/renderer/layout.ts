import type { Align, ResolvedSpec } from './spec';

const RTL_RE = /[\u0590-\u05FF\u0600-\u06FF\u0750-\u077F\u08A0-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFF]/;
const LTR_RE = /[A-Za-z\u00C0-\u024F]/;

/** First strong character decides, like the Unicode bidi algorithm. */
export function detectDirection(text: string): 'rtl' | 'ltr' {
  for (const ch of text) {
    if (RTL_RE.test(ch)) return 'rtl';
    if (LTR_RE.test(ch)) return 'ltr';
  }
  return 'ltr';
}

export type MeasureFn = (text: string, fontSize: number) => number;

/** Approximate width by char class (no DOM). Slightly pessimistic on purpose. */
export const approxMeasure: MeasureFn = (text, fontSize) => {
  let em = 0;
  for (const ch of text) {
    if (ch === ' ') em += 0.28;
    else if (/[\u0300-\u036F\u064B-\u065F]/.test(ch)) em += 0;
    else if (RTL_RE.test(ch)) em += 0.6;
    else if (/[A-Z0-9]/.test(ch)) em += 0.68;
    else if (/[a-z]/.test(ch)) em += 0.56;
    else if ((ch.codePointAt(0) ?? 0) > 0x2e7f) em += 1;
    else em += 0.4;
  }
  return em * fontSize;
};

/** Greedy word wrap. A single word wider than maxWidth is split by characters. */
export function wrapText(text: string, maxWidth: number, fontSize: number, measure: MeasureFn = approxMeasure): string[] {
  const lines: string[] = [];
  let line = '';
  const push = () => { if (line) lines.push(line); line = ''; };
  for (const word of text.split(/\s+/).filter(Boolean)) {
    const trial = line ? `${line} ${word}` : word;
    if (measure(trial, fontSize) <= maxWidth) { line = trial; continue; }
    push();
    if (measure(word, fontSize) <= maxWidth) { line = word; continue; }
    for (const ch of word) {
      if (line && measure(line + ch, fontSize) > maxWidth) push();
      line += ch;
    }
  }
  push();
  return lines;
}

/** Largest font size in [min,max] whose wrapped text fits maxWidth and maxHeight. */
export function fitText(
  text: string, maxWidth: number, maxHeight: number, maxSize: number, minSize: number,
  lineHeight = 1.25, measure: MeasureFn = approxMeasure,
): { fontSize: number; lines: string[]; height: number } {
  for (let size = Math.floor(maxSize); size >= minSize; size -= 2) {
    const lines = wrapText(text, maxWidth, size, measure);
    const height = lines.length * size * lineHeight;
    if (height <= maxHeight) return { fontSize: size, lines, height };
  }
  // Last resort: min size, drop lines that do not fit.
  const size = minSize;
  const all = wrapText(text, maxWidth, size, measure);
  const n = Math.max(1, Math.floor(maxHeight / (size * lineHeight)));
  const lines = all.slice(0, n);
  if (all.length > n) lines[n - 1] = lines[n - 1].replace(/\s*\S{0,3}$/, '') + '\u2026';
  return { fontSize: size, lines, height: lines.length * size * lineHeight };
}

export interface TextBlock { lines: string[]; fontSize: number; lineHeight: number; x: number; y: number; anchor: 'start' | 'middle' | 'end' }
export interface Layout {
  rtl: boolean;
  headline: TextBlock;
  subline?: TextBlock;
  cta?: { text: string; fontSize: number; rect: { x: number; y: number; width: number; height: number; rx: number }; textX: number; textY: number };
  logo?: { x: number; y: number; width: number; height: number };
}

const LH = 1.25;

function anchorFor(align: Align, rtl: boolean): 'start' | 'middle' | 'end' {
  if (align === 'center') return 'middle';
  // 'start' follows reading direction: right edge for RTL.
  const left = (align === 'start') !== rtl;
  return left ? 'start' : 'end';
}

export function computeLayout(spec: ResolvedSpec, measure: MeasureFn = approxMeasure): Layout {
  const { width: W, height: H, margin: m } = spec;
  const rtl = spec.direction === 'auto' ? detectDirection(spec.headline) === 'rtl' : spec.direction === 'rtl';
  const anchor = anchorFor(spec.align, rtl);
  const contentW = W - 2 * m;
  const x = anchor === 'start' ? m : anchor === 'end' ? W - m : W / 2;

  // Story: keep clear of app UI (top ~250, bottom ~340 at 1080x1920).
  const safeTop = Math.max(m, spec.canvas === 'story' ? 250 : 0);
  const safeBottom = Math.max(m, spec.canvas === 'story' ? 340 : 0);

  let top = safeTop;
  let bottom = H - safeBottom;
  let logo: Layout['logo'];
  if (spec.logo) {
    const lw = Math.min(spec.logo.size, contentW);
    const [v, h] = spec.logo.position.split('-') as ['top' | 'bottom', 'left' | 'center' | 'right'];
    const lx = h === 'left' ? m : h === 'right' ? W - m - lw : (W - lw) / 2;
    const ly = v === 'top' ? safeTop : H - safeBottom - lw;
    logo = { x: lx, y: ly, width: lw, height: lw };
    if (v === 'top') top = ly + lw + m / 2; else bottom = ly - m / 2;
  }

  const gap = Math.round(m / 3);
  const avail = Math.max(120, bottom - top);
  const ctaSize = Math.round(W * 0.034);
  const ctaH = spec.cta ? Math.round(ctaSize * 2.1) : 0;
  const textAvail = Math.max(80, avail - (spec.cta ? ctaH + gap * 2 : 0));
  const hf = fitText(spec.headline, contentW, spec.subline ? textAvail * 0.65 : textAvail, Math.round(W * 0.095), 28, LH, measure);
  const sf = spec.subline
    ? fitText(spec.subline, contentW, Math.max(40, textAvail - hf.height - gap), Math.round(W * 0.045), 20, 1.35, measure)
    : undefined;

  let cta: { text: string; fontSize: number; width: number } | undefined;
  if (spec.cta) {
    const fit = fitText(spec.cta, contentW - ctaSize * 2.4, ctaSize * 1.3, ctaSize, 18, 1, measure);
    const text = fit.lines[0];
    cta = { text, fontSize: fit.fontSize, width: Math.min(contentW, measure(text, fit.fontSize) + fit.fontSize * 2.4) };
  }

  const total = hf.height + (sf ? gap + sf.height : 0) + (cta ? gap * 2 + ctaH : 0);
  let y = top + Math.max(0, (avail - total) / 2);

  const headline: TextBlock = { lines: hf.lines, fontSize: hf.fontSize, lineHeight: LH, x, y: y + hf.fontSize, anchor };
  y += hf.height;
  let subline: TextBlock | undefined;
  if (sf) {
    y += gap;
    subline = { lines: sf.lines, fontSize: sf.fontSize, lineHeight: 1.35, x, y: y + sf.fontSize, anchor };
    y += sf.height;
  }
  let ctaOut: Layout['cta'];
  if (cta) {
    y += gap * 2;
    const rx = anchor === 'start' ? m : anchor === 'end' ? W - m - cta.width : (W - cta.width) / 2;
    ctaOut = {
      text: cta.text, fontSize: cta.fontSize,
      rect: { x: rx, y, width: cta.width, height: ctaH, rx: ctaH / 2 },
      textX: rx + cta.width / 2, textY: y + ctaH / 2 + cta.fontSize * 0.35,
    };
  }
  return { rtl, headline, subline, cta: ctaOut, logo };
}
