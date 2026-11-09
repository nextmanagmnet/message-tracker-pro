import { useMemo } from 'react';
import { renderPostSvg, svgToDataUrl } from './svg';
import { SpecError, validateSpec, type PostSpec } from './spec';

/** Safe preview: SVG shown through <img src=data URL> (scripts never run in image context). */
export function PostPreview({ spec, className }: { spec: PostSpec; className?: string }) {
  const result = useMemo(() => {
    try {
      const { width, height } = validateSpec(spec);
      return { src: svgToDataUrl(renderPostSvg(spec)), width, height };
    } catch (e) {
      return { error: e instanceof SpecError ? e.message : 'Could not render preview' };
    }
  }, [spec]);

  if ('error' in result) return <div role="alert" className={className}>{result.error}</div>;
  return (
    <img
      src={result.src}
      width={result.width}
      height={result.height}
      alt={spec.headline}
      className={className}
      style={{ maxWidth: '100%', height: 'auto' }}
    />
  );
}
