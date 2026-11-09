import { describe, expect, it } from 'vitest';
import { approxMeasure, computeLayout, detectDirection, wrapText } from './layout';
import { CANVAS_PRESETS, SpecError, validateSpec, type CanvasPreset } from './spec';
import { escapeXml, renderPostSvg } from './svg';

const AR = { headline: 'عرض خاص لفترة محدودة على جميع المنتجات', subline: 'اطلب الآن واستمتع بتوصيل مجاني لجميع الطلبات', cta: 'اطلب الآن' };
const EN = { headline: 'Big weekend sale on everything', subline: 'Order today', cta: 'Shop now' };

describe('direction', () => {
  it('detects scripts', () => {
    expect(detectDirection('عرض خاص')).toBe('rtl');
    expect(detectDirection('Sale')).toBe('ltr');
    expect(detectDirection('50% عرض')).toBe('rtl');
    expect(detectDirection('123')).toBe('ltr');
  });
});

describe('wrapText', () => {
  it('never exceeds width', () => {
    for (const t of [AR.headline, EN.subline + ' ' + EN.headline, 'x'.repeat(200)]) {
      for (const size of [24, 60, 100]) {
        for (const l of wrapText(t, 600, size)) expect(approxMeasure(l, size)).toBeLessThanOrEqual(600);
      }
    }
  });
});

describe('escaping', () => {
  it('escapes xml', () => {
    expect(escapeXml(`<a & "b" 'c'>`)).toBe('&lt;a &amp; &quot;b&quot; &#39;c&#39;&gt;');
    const svg = renderPostSvg({ headline: '<script>x</script> & "q"' });
    expect(svg).not.toContain('<script>');
    expect(svg).toContain('&lt;script&gt;');
  });
});

describe('svg direction', () => {
  it('rtl for Arabic', () => {
    const svg = renderPostSvg(AR);
    expect(svg).toContain('direction="rtl"');
    expect(svg).toContain('text-anchor="middle"');
    expect(svg).toContain('Cairo');
    expect(renderPostSvg({ ...AR, align: 'start' })).toContain('text-anchor="end"');
  });
  it('ltr for English', () => {
    const svg = renderPostSvg({ ...EN, align: 'start' });
    expect(svg).toContain('direction="ltr"');
    expect(svg).toContain('text-anchor="start"');
    expect(svg).not.toContain('direction="rtl"');
  });
  it('explicit direction wins', () => {
    expect(renderPostSvg({ ...EN, direction: 'rtl' })).toContain('direction="rtl"');
  });
  it('includes logo and cta pill', () => {
    const svg = renderPostSvg({ ...EN, logo: { url: 'https://example.com/logo.png' } });
    expect(svg).toContain('<image href="https://example.com/logo.png"');
    expect(svg).toContain('rx=');
  });
});

describe('validation', () => {
  it('rejects bad input', () => {
    expect(() => validateSpec({ headline: '   ' })).toThrow(SpecError);
    expect(() => validateSpec({ headline: 'x', logo: { url: 'javascript:alert(1)' } })).toThrow(/URL/);
    expect(() => validateSpec({ headline: 'x', colors: { text: 'red;}<' } })).toThrow(/colour/);
    expect(() => validateSpec({ headline: 'x', backgroundImage: 'file:///c' })).toThrow(SpecError);
  });
  it('clamps', () => {
    const s = validateSpec({ headline: 'x', overlay: 5, margin: 1, logo: { url: 'https://a/b.png', size: 9999 } });
    expect(s.overlay).toBe(1);
    expect(s.margin).toBe(24);
    expect(s.logo?.size).toBe(360);
  });
});

describe('layout stays inside canvas', () => {
  const long = { headline: AR.headline.repeat(3), subline: AR.subline.repeat(4), cta: AR.cta };
  for (const preset of Object.keys(CANVAS_PRESETS) as CanvasPreset[]) {
    for (const [name, content] of Object.entries({ AR, EN, long })) {
      for (const position of ['top-left', 'bottom-right', 'top-center'] as const) {
        it(`${preset} ${position} ${name}`, () => {
          const spec = validateSpec({ ...content, canvas: preset, logo: { url: 'https://a/b.png', position } });
          const L = computeLayout(spec);
          const { width: W, height: H } = spec;
          const inside = (x: number, y: number, w: number, h: number) => {
            expect(x).toBeGreaterThanOrEqual(0);
            expect(y).toBeGreaterThanOrEqual(0);
            expect(x + w).toBeLessThanOrEqual(W);
            expect(y + h).toBeLessThanOrEqual(H);
          };
          if (L.logo) inside(L.logo.x, L.logo.y, L.logo.width, L.logo.height);
          if (L.cta) inside(L.cta.rect.x, L.cta.rect.y, L.cta.rect.width, L.cta.rect.height);
          for (const b of [L.headline, L.subline]) {
            if (!b) continue;
            expect(b.y - b.fontSize).toBeGreaterThanOrEqual(0);
            expect(b.y + (b.lines.length - 1) * b.fontSize * b.lineHeight).toBeLessThanOrEqual(H);
            for (const l of b.lines) expect(approxMeasure(l, b.fontSize)).toBeLessThanOrEqual(W - 2 * spec.margin + 0.001);
          }
        });
      }
    }
  }
});
