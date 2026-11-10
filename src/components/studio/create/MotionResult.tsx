import { useTranslation } from "react-i18next";
import { Info, Sparkles } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { StoryboardPreview } from "@/modules/studio/video/StoryboardPreview";
import type { StoryboardResult } from "@/modules/studio/video/types";

// Frontend mirror of what supabase/functions/studio-ugc returns.
export type UgcResult = {
  jobId: string;
  script: { hook: string; body: string; cta: string };
  needs_render: boolean;
  ai_generated: boolean;
  disclosure: { platform: string; aiGeneratedLabel: boolean; captionNote: boolean }[];
};

const RenderLater = () => {
  const { t } = useTranslation("studioCreate");
  return (
    <p role="note" className="flex gap-2 items-start rounded-xl border bg-muted/40 p-4 text-base">
      <Info className="w-5 h-5 shrink-0 mt-0.5" />{t("renderLater")}
    </p>
  );
};

export const VideoResult = ({ result }: { result: StoryboardResult }) => (
  <div className="space-y-4">
    <RenderLater />
    <StoryboardPreview storyboard={result.storyboard} />
  </div>
);

export const UgcResultView = ({ result }: { result: UgcResult }) => {
  const { t } = useTranslation("studioCreate");
  const label = result.disclosure.filter((d) => d.aiGeneratedLabel).map((d) => t(`platforms.${d.platform}`, { defaultValue: d.platform }));
  const note = result.disclosure.some((d) => d.captionNote);
  const parts: [string, string][] = [["hook", result.script.hook], ["body", result.script.body], ["scriptCta", result.script.cta]];
  return (
    <div className="space-y-4">
      <RenderLater />
      <section className="rounded-2xl border p-4 space-y-4">
        <header className="flex flex-wrap items-center justify-between gap-2">
          <h3 className="text-lg font-semibold">{t("scriptTitle")}</h3>
          {/* Always shown: the function marks every UGC output ai_generated. */}
          <Badge variant="secondary" className="gap-1"><Sparkles className="w-3.5 h-3.5" />{t("aiGenerated")}</Badge>
        </header>
        {parts.map(([k, v]) => (
          <div key={k} className="space-y-1">
            <p className="text-sm text-muted-foreground">{t(k)}</p>
            <p className="text-lg whitespace-pre-line" dir="auto">{v}</p>
          </div>
        ))}
      </section>
      <section className="rounded-2xl border border-amber-500/50 bg-amber-500/10 p-4 space-y-2">
        <h3 className="font-semibold">{t("disclosureTitle")}</h3>
        {label.length > 0 && <p>{t("disclosureLabel", { platforms: label.join(t("listSep")) })}</p>}
        {note && <p>{t("disclosureCaption")}</p>}
        <p className="text-sm text-muted-foreground">{t("disclosureNotReal")}</p>
      </section>
    </div>
  );
};
