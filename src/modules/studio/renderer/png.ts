/**
 * Browser-only. Rasterises an SVG string to a PNG Blob.
 * Call after the page has loaded the fonts used in the SVG (we await document.fonts.ready).
 * Limit: an SVG drawn via <img> cannot fetch external resources, so background/logo images
 * must be data: URIs (inline them first) or the canvas will render them blank.
 */
export async function svgToPngBlob(svg: string, width: number, height: number, timeoutMs = 15000): Promise<Blob> {
  if (typeof document === 'undefined') throw new Error('svgToPngBlob must run in the browser');
  if (!(width > 0 && height > 0 && width <= 4096 && height <= 4096)) throw new Error('Invalid PNG size');
  try { await document.fonts?.ready; } catch { /* fonts API unavailable: continue */ }

  const url = URL.createObjectURL(new Blob([svg], { type: 'image/svg+xml;charset=utf-8' }));
  try {
    const img = new Image();
    await new Promise<void>((resolve, reject) => {
      const t = setTimeout(() => reject(new Error('Timed out loading SVG')), timeoutMs);
      img.onload = () => { clearTimeout(t); resolve(); };
      img.onerror = () => { clearTimeout(t); reject(new Error('Failed to load SVG as image')); };
      img.src = url;
    });
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d');
    if (!ctx) throw new Error('Canvas 2D context unavailable');
    ctx.drawImage(img, 0, 0, width, height);
    return await new Promise<Blob>((resolve, reject) => {
      const t = setTimeout(() => reject(new Error('Timed out encoding PNG')), timeoutMs);
      canvas.toBlob((b) => {
        clearTimeout(t);
        if (b) resolve(b); else reject(new Error('PNG encoding failed (tainted canvas?)'));
      }, 'image/png');
    });
  } finally {
    URL.revokeObjectURL(url);
  }
}
