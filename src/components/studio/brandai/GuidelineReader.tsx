import { useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Loader2, ScanText } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { invokeFn } from "@/components/leads/shared";
import { ColorPicker } from "@/components/studio/StudioBits";
import { draftFromGuideline, guidelinePatch, type Guideline, type GuidelineDraft } from "@/modules/studio/brandai";
import { applyToBrand, type BrandAiProps } from "./apply";

/** "Read my brand guideline": extract, let the owner edit, then save. Nothing is saved before they confirm. */
export const GuidelineReader = (p: BrandAiProps) => {
  const { t } = useTranslation("studioBrandAi");
  const [draft, setDraft] = useState<GuidelineDraft | null>(null);
  const [busy, setBusy] = useState<"read" | "save" | null>(null);
  const path = p.state.guidelinePath;
  const set = (x: Partial<GuidelineDraft>) => setDraft((d) => (d ? { ...d, ...x } : d));
  const lines = (s: string) => s.split("\n");

  const read = async () => {
    if (!path || !p.brandId) return;
    setBusy("read");
    try {
      const res = await invokeFn<{ guideline: Guideline }>("studio-brand-ai", {
        agencyId: p.agencyId, action: "read-guideline", brandId: p.brandId, path,
      });
      setDraft(draftFromGuideline(res.guideline));
    } catch (e) {
      toast.error((e as { code?: string }).code === "no_credits" ? t("gl.noCredits") : t("gl.failed"));
    } finally {
      setBusy(null);
    }
  };

  const save = async () => {
    if (!draft) return;
    setBusy("save");
    try {
      const { patch, extras } = guidelinePatch(draft, p.state);
      await applyToBrand(p, patch, extras);
      toast.success(t("gl.saved"));
    } catch {
      toast.error(t("gl.saveFailed"));
    } finally {
      setBusy(null);
    }
  };

  return (
    <div className="space-y-4">
      {!draft && <p className="text-muted-foreground">{t("gl.intro")}</p>}
      {!path && <p className="text-sm text-muted-foreground">{t("gl.need")}</p>}
      <Button size="lg" variant={draft ? "outline" : "default"} className="h-12" disabled={!path || !p.brandId || busy !== null} onClick={read}>
        {busy === "read" ? <Loader2 className="w-4 h-4 me-2 animate-spin" /> : <ScanText className="w-4 h-4 me-2" />}
        {busy === "read" ? t("gl.reading") : t("gl.read")}
      </Button>
      {draft && (
        <div className="space-y-5 rounded-2xl border p-4">
          <p className="text-sm text-muted-foreground">{t("gl.reviewHint")}</p>
          <div className="space-y-2">
            <label className="font-medium">{t("gl.colors")}</label>
            {draft.colors.length ? <ColorPicker value={draft.colors} onChange={(colors) => set({ colors })} />
              : <p className="text-sm text-muted-foreground">{t("gl.noColors")}</p>}
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-2"><label className="font-medium">{t("gl.headingFont")}</label>
              <Input dir="ltr" value={draft.heading} onChange={(e) => set({ heading: e.target.value })} /></div>
            <div className="space-y-2"><label className="font-medium">{t("gl.bodyFont")}</label>
              <Input dir="ltr" value={draft.body} onChange={(e) => set({ body: e.target.value })} /></div>
          </div>
          <div className="space-y-2"><label className="font-medium">{t("gl.tone")}</label>
            <Textarea rows={2} value={draft.tone} onChange={(e) => set({ tone: e.target.value })} /></div>
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-2"><label className="font-medium">{t("gl.dos")}</label>
              <Textarea rows={4} value={draft.dos.join("\n")} onChange={(e) => set({ dos: lines(e.target.value) })} /></div>
            <div className="space-y-2"><label className="font-medium">{t("gl.donts")}</label>
              <Textarea rows={4} value={draft.donts.join("\n")} onChange={(e) => set({ donts: lines(e.target.value) })} /></div>
          </div>
          <Button size="lg" className="h-12" disabled={busy !== null} onClick={save}>
            {busy === "save" && <Loader2 className="w-4 h-4 me-2 animate-spin" />}{t("gl.save")}
          </Button>
        </div>
      )}
    </div>
  );
};
