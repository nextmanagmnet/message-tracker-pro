import { useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Loader2, Sparkles } from "lucide-react";
import { Button } from "@/components/ui/button";
import { invokeFn } from "@/components/leads/shared";
import { directionPatch, type Direction } from "@/modules/studio/brandai";
import { applyToBrand, type BrandAiProps } from "./apply";

/** "Make me a brand": three style directions as cards with live swatches and a sample post. */
export const DirectionPicker = (p: BrandAiProps) => {
  const { t, i18n } = useTranslation("studioBrandAi");
  const [dirs, setDirs] = useState<Direction[] | null>(null);
  const [busy, setBusy] = useState<"make" | number | null>(null);
  const [used, setUsed] = useState<number | null>(null);
  const ready = !!p.state.category && !!p.state.description.trim() && !!p.state.vibe.trim();

  const make = async () => {
    setBusy("make");
    setUsed(null);
    try {
      const res = await invokeFn<{ directions: Direction[] }>("studio-brand-ai", {
        agencyId: p.agencyId, action: "directions", category: p.state.category,
        description: p.state.description.trim(), vibe: p.state.vibe.trim(),
        language: i18n.language === "en" ? "en" : "ar",
      });
      setDirs(res.directions);
    } catch (e) {
      toast.error((e as { code?: string }).code === "no_credits" ? t("dir.noCredits") : t("dir.failed"));
    } finally {
      setBusy(null);
    }
  };

  const use = async (i: number) => {
    setBusy(i);
    try {
      const { patch, extras } = directionPatch(dirs![i]);
      await applyToBrand(p, patch, extras);
      setUsed(i);
      toast.success(t("dir.used"));
    } catch {
      toast.error(t("dir.saveFailed"));
    } finally {
      setBusy(null);
    }
  };

  return (
    <div className="space-y-4">
      {!dirs && <p className="text-muted-foreground">{t("dir.intro")}</p>}
      {!ready && <p className="text-sm text-muted-foreground">{t("dir.need")}</p>}
      <Button size="lg" variant={dirs ? "outline" : "default"} className="h-12" disabled={!ready || busy !== null} onClick={make}>
        {busy === "make" ? <Loader2 className="w-4 h-4 me-2 animate-spin" /> : <Sparkles className="w-4 h-4 me-2" />}
        {busy === "make" ? t("dir.making") : dirs ? t("dir.again") : t("dir.make")}
      </Button>
      {dirs && (
        <div className="grid gap-4 sm:grid-cols-3">
          {dirs.map((d, i) => (
            <div key={i} className={`rounded-2xl border p-3 space-y-3 ${used === i ? "border-primary" : ""}`}>
              <div className="rounded-xl p-4 min-h-28 flex flex-col justify-center gap-1"
                style={{ background: d.palette.colors[0], color: d.palette.text }}>
                <div className="text-lg font-bold leading-snug" style={{ fontFamily: `'${d.fonts.heading}', sans-serif` }}>{d.headlines[0]}</div>
                <div className="text-sm opacity-90" style={{ fontFamily: `'${d.fonts.body}', sans-serif` }}>{d.headlines[1]}</div>
              </div>
              <div className="flex gap-1" aria-hidden>
                {d.palette.colors.map((c, j) => <span key={j} className="h-6 flex-1 rounded-md border" style={{ background: c }} />)}
              </div>
              <div className="font-semibold">{d.name}</div>
              <p className="text-sm text-muted-foreground">{d.tone}</p>
              <p className="text-xs text-muted-foreground" dir="ltr">{t("dir.fonts", { heading: d.fonts.heading, body: d.fonts.body })}</p>
              <Button className="w-full" disabled={busy !== null} onClick={() => use(i)}>
                {busy === i && <Loader2 className="w-4 h-4 me-2 animate-spin" />}{busy === i ? t("dir.saving") : t("dir.use")}
              </Button>
            </div>
          ))}
        </div>
      )}
    </div>
  );
};
