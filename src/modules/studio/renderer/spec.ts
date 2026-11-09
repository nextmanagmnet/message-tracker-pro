export const CANVAS_PRESETS = {
  square: { width: 1080, height: 1080 },
  portrait: { width: 1080, height: 1350 },
  story: { width: 1080, height: 1920 },
} as const;
export type CanvasPreset = keyof typeof CANVAS_PRESETS;
export type Direction = 'rtl' | 'ltr' | 'auto';
export type Align = 'start' | 'center' | 'end';
export type LogoPosition =
  | 'top-left' | 'top-center' | 'top-right'
  | 'bottom-left' | 'bottom-center' | 'bottom-right';

export interface PostSpec {
  canvas?: CanvasPreset;
  /** Image URL or data: URI. Ignored if absent. */
  backgroundImage?: string;
  /** Solid colour, or two colours for a vertical gradient. */
  background?: string | [string, string];
  /** 0..1 black overlay on top of the background. */
  overlay?: number;
  headline: string;
  subline?: string;
  cta?: string;
  logo?: { url: string; position?: LogoPosition; size?: number };
  colors?: { text?: string; accent?: string; ctaText?: string };
  fonts?: string[];
  direction?: Direction;
  align?: Align;
  /** Safe margin in px (clamped 24..200). */
  margin?: number;
}

export interface ResolvedSpec {
  canvas: CanvasPreset;
  width: number;
  height: number;
  backgroundImage?: string;
  background: string | [string, string];
  overlay: number;
  headline: string;
  subline?: string;
  cta?: string;
  logo?: { url: string; position: LogoPosition; size: number };
  colors: { text: string; accent: string; ctaText: string };
  fonts: string[];
  direction: Direction;
  align: Align;
  margin: number;
}

export class SpecError extends Error {
  constructor(message: string) {
    super(message);
    this.name = 'SpecError';
  }
}

export const DEFAULT_FONTS = ['Cairo', 'Tajawal', 'Noto Sans Arabic'];
const COLOR_RE = /^(#[0-9a-fA-F]{3,8}|[a-zA-Z]{3,20}|rgba?\([\d\s.,%]+\)|hsla?\([\d\s.,%deg]+\))$/;
const URL_RE = /^(https?:\/\/|data:image\/|blob:|\/)/i;
const POSITIONS: LogoPosition[] = ['top-left', 'top-center', 'top-right', 'bottom-left', 'bottom-center', 'bottom-right'];

const clamp = (n: number, lo: number, hi: number) => Math.min(hi, Math.max(lo, n));
const clean = (s: string | undefined) => (s ?? '').replace(/\s+/g, ' ').trim() || undefined;

function color(v: string | undefined, fallback: string, name: string): string {
  if (v === undefined) return fallback;
  if (!COLOR_RE.test(v.trim())) throw new SpecError(`Invalid colour for ${name}: "${v}"`);
  return v.trim();
}
function url(v: string, name: string): string {
  if (!URL_RE.test(v.trim())) throw new SpecError(`${name} must be an http(s), data:image, blob: or root-relative URL`);
  return v.trim();
}

/** Validates and normalises a spec. Throws SpecError with a clear message. */
export function validateSpec(spec: PostSpec): ResolvedSpec {
  const canvas = spec.canvas ?? 'square';
  if (!(canvas in CANVAS_PRESETS)) throw new SpecError(`Unknown canvas preset "${canvas}"`);
  const headline = clean(spec.headline);
  if (!headline) throw new SpecError('Headline is required and cannot be empty');
  if (headline.length > 200) throw new SpecError('Headline is too long (max 200 characters)');
  const subline = clean(spec.subline);
  if (subline && subline.length > 400) throw new SpecError('Subline is too long (max 400 characters)');
  const cta = clean(spec.cta);
  if (cta && cta.length > 60) throw new SpecError('Call to action is too long (max 60 characters)');
  if (spec.direction && !['rtl', 'ltr', 'auto'].includes(spec.direction)) throw new SpecError('Invalid direction');
  if (spec.align && !['start', 'center', 'end'].includes(spec.align)) throw new SpecError('Invalid align');

  let background: string | [string, string] = '#111827';
  if (Array.isArray(spec.background)) {
    background = [color(spec.background[0], '#111827', 'background'), color(spec.background[1], '#111827', 'background')];
  } else if (spec.background !== undefined) {
    background = color(spec.background, '#111827', 'background');
  }

  let logo: ResolvedSpec['logo'];
  if (spec.logo) {
    const position = spec.logo.position ?? 'top-right';
    if (!POSITIONS.includes(position)) throw new SpecError(`Invalid logo position "${position}"`);
    const size = spec.logo.size ?? 160;
    if (!Number.isFinite(size)) throw new SpecError('Logo size must be a number');
    logo = { url: url(spec.logo.url, 'Logo URL'), position, size: clamp(size, 48, 360) };
  }

  const { width, height } = CANVAS_PRESETS[canvas];
  const margin = spec.margin ?? 72;
  if (!Number.isFinite(margin)) throw new SpecError('Margin must be a number');
  const fonts = (spec.fonts ?? []).map((f) => f.replace(/["'<>&;{}]/g, '').trim()).filter(Boolean);

  return {
    canvas, width, height,
    backgroundImage: spec.backgroundImage ? url(spec.backgroundImage, 'Background image') : undefined,
    background,
    overlay: clamp(Number.isFinite(spec.overlay) ? (spec.overlay as number) : 0.35, 0, 1),
    headline, subline, cta, logo,
    colors: {
      text: color(spec.colors?.text, '#ffffff', 'text'),
      accent: color(spec.colors?.accent, '#f59e0b', 'accent'),
      ctaText: color(spec.colors?.ctaText, '#111827', 'ctaText'),
    },
    fonts: [...fonts, ...DEFAULT_FONTS],
    direction: spec.direction ?? 'auto',
    align: spec.align ?? 'center',
    margin: clamp(margin, 24, 200),
  };
}
