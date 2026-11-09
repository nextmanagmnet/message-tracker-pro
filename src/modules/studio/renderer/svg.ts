import { approxMeasure, computeLayout, type MeasureFn, type TextBlock } from './layout';
import { validateSpec, type PostSpec } from './spec';

const XML_ENTITIES: Record<string, string> = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
export function escapeXml(s: string): string {
  return s.replace(/[&<>"']/g, (c) => XML_ENTITIES[c]);
}

/** Renders a standalone SVG. Fonts must be loaded by the host page (or embedded as @font-face by the caller). */
export function renderPostSvg(input: PostSpec, measure: MeasureFn = approxMeasure): string {
  const spec = validateSpec(input);
  const L = computeLayout(spec, measure);
  const { width: W, height: H, colors } = spec;
  const family = [...spec.fonts.map((f) => (/\s/.test(f) ? `'${f}'` : f)), 'sans-serif'].join(', ');
  const dir = L.rtl ? 'rtl' : 'ltr';

  const text = (b: TextBlock, weight: number, fill: string) =>
    `<text x="${b.x}" y="${b.y}" font-size="${b.fontSize}" font-weight="${weight}" fill="${escapeXml(fill)}" text-anchor="${b.anchor}" direction="${dir}" style="unicode-bidi:plaintext">` +
    b.lines.map((l, i) => `<tspan x="${b.x}" dy="${i === 0 ? 0 : b.fontSize * b.lineHeight}">${escapeXml(l)}</tspan>`).join('') +
    '</text>';

  const bg = Array.isArray(spec.background)
    ? `<defs><linearGradient id="bg" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${escapeXml(spec.background[0])}"/><stop offset="1" stop-color="${escapeXml(spec.background[1])}"/></linearGradient></defs><rect width="${W}" height="${H}" fill="url(#bg)"/>`
    : `<rect width="${W}" height="${H}" fill="${escapeXml(spec.background)}"/>`;

  const parts = [
    `<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="${W}" height="${H}" viewBox="0 0 ${W} ${H}" font-family="${escapeXml(family)}">`,
    bg,
    spec.backgroundImage
      ? `<image href="${escapeXml(spec.backgroundImage)}" x="0" y="0" width="${W}" height="${H}" preserveAspectRatio="xMidYMid slice"/>`
      : '',
    spec.overlay > 0 ? `<rect width="${W}" height="${H}" fill="#000" fill-opacity="${spec.overlay}"/>` : '',
    L.logo && spec.logo
      ? `<image href="${escapeXml(spec.logo.url)}" x="${L.logo.x}" y="${L.logo.y}" width="${L.logo.width}" height="${L.logo.height}" preserveAspectRatio="xMidYMid meet"/>`
      : '',
    text(L.headline, 800, colors.text),
    L.subline ? text(L.subline, 500, colors.text) : '',
    L.cta
      ? `<rect x="${L.cta.rect.x}" y="${L.cta.rect.y}" width="${L.cta.rect.width}" height="${L.cta.rect.height}" rx="${L.cta.rect.rx}" fill="${escapeXml(colors.accent)}"/>` +
        `<text x="${L.cta.textX}" y="${L.cta.textY}" font-size="${L.cta.fontSize}" font-weight="700" fill="${escapeXml(colors.ctaText)}" text-anchor="middle" direction="${dir}" style="unicode-bidi:plaintext">${escapeXml(L.cta.text)}</text>`
      : '',
    '</svg>',
  ];
  return parts.filter(Boolean).join('');
}

export function svgToDataUrl(svg: string): string {
  return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`;
}
