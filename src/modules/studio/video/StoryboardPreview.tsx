import { useTranslation } from 'react-i18next';
import { PostPreview } from '../renderer/PostPreview';
import type { PostSpec } from '../renderer/spec';
import type { Scene, Storyboard } from './types';

/** First text line is the headline, the rest the subline. Scenes with no text show the plain background. */
export function sceneSpec(scene: Scene, backgroundImage?: string): PostSpec | null {
  if (!scene.textLines.length) return null;
  return {
    canvas: 'story',
    headline: scene.textLines[0],
    subline: scene.textLines.slice(1).join(' ') || undefined,
    backgroundImage,
    background: ['#1f2937', '#111827'],
    direction: 'auto',
  };
}

interface Props {
  storyboard: Storyboard;
  /** Optional picture per scene (same order), once pictures exist. */
  sceneImages?: (string | undefined)[];
}

export function StoryboardPreview({ storyboard, sceneImages }: Props) {
  const { t } = useTranslation('studioVideo');
  return (
    <section aria-label={storyboard.title} className="space-y-3">
      <header className="flex flex-wrap items-baseline justify-between gap-2">
        <h3 className="text-lg font-semibold">{storyboard.title}</h3>
        <span className="text-sm text-muted-foreground">
          {t('total', { count: storyboard.totalSec })} · {t('scenesCount', { count: storyboard.scenes.length })}
        </span>
      </header>
      <ol className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        {storyboard.scenes.map((scene, i) => {
          const spec = sceneSpec(scene, sceneImages?.[i]);
          return (
            <li key={i} className="space-y-2 rounded-lg border p-2">
              <div className="flex items-center justify-between text-xs text-muted-foreground">
                <span>{t('scene', { n: i + 1 })}</span>
                <span>{t('seconds', { count: scene.durationSec })}</span>
              </div>
              {spec ? (
                <PostPreview spec={spec} className="w-full rounded" />
              ) : (
                <div className="aspect-[9/16] w-full rounded bg-muted" aria-label={t('noText')} />
              )}
              {scene.voiceover && (
                <p className="text-sm" dir="auto">
                  <span className="text-muted-foreground">{t('voiceover')}: </span>
                  {scene.voiceover}
                </p>
              )}
              {i > 0 && <p className="text-xs text-muted-foreground">{t(`transition.${scene.transition}`)}</p>}
            </li>
          );
        })}
      </ol>
    </section>
  );
}
