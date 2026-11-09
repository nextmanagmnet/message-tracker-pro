import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { StrategyView } from "@/components/studio/StrategyView";
import { ColorPicker, FileUpload, Loading, NotReady, SetupLink, ToneChips } from "@/components/studio/StudioBits";
import { fromBrand, saveBrandRow, toRow, uploadBrandFile, useStudioBrand } from "@/components/studio/useStudioBrand";
import { DirectionPicker } from "@/components/studio/brandai/DirectionPicker";
import { GuidelineReader } from "@/components/studio/brandai/GuidelineReader";
import { withBrandFonts } from "@/modules/studio/brandai";
import { emptySetup, type SetupState } from "@/modules/studio/setup";

const Brand = () => {
  const { t } = useTranslation("studioBrand");
  const { agencyId, loading, failed, missing, brand, strategy, refetch } = useStudioBrand();
  const [s, setS] = useState<SetupState>(emptySetup);
  const [notes, setNotes] = useState("");
  const [busy, setBusy] = useState<string | null>(null);
  const init = useRef<string | null>(null);

  useEffect(() => {
    if (!brand || init.current === brand.id) return;
    init.current = brand.id;
    setS(fromBrand(brand));
    setNotes(brand.notes ?? "");
  }, [brand]);

  const title = t("title");
  if (loading) return <DashboardLayout title={title}><Loading /></DashboardLayout>;
  if (missing || failed || !agencyId) return <DashboardLayout title={title}><NotReady error={failed} /></DashboardLayout>;
  if (!brand) {
    return (
      <DashboardLayout title={title}>
        <div className="max-w-md mx-auto text-center py-16 space-y-4">
          <p className="text-lg">{t("empty")}</p>
          <SetupLink label={t("startSetup")} />
        </div>
      </DashboardLayout>
    );
  }

  const patch = (p: Partial<SetupState>) => setS((x) => ({ ...x, ...p }));

  const save = async (state = s, n = notes) => {
    await saveBrandRow(agencyId, brand.id, state, { ...withBrandFonts(brand.fonts, toRow(state)), notes: n.trim() || null });
    await refetch();
  };

  const onSave = async () => {
    setBusy("save");
    try {
      await save();
      toast.success(t("saved"));
    } catch {
      toast.error(t("saveFailed"));
    } finally {
      setBusy(null);
    }
  };

  const onLogo = async (f: File) => {
    setBusy("logo");
    try {
      const path = await uploadBrandFile(agencyId, brand.id, f, "logo");
      const state = { ...s, logoPath: path };
      setS(state);
      await save(state);
    } catch {
      toast.error(t("uploadFailed"));
    } finally {
      setBusy(null);
    }
  };

  const ai = {
    agencyId, brandId: brand.id, state: s, fonts: brand.fonts, extra: { notes: notes.trim() || null },
    ensureBrand: async () => brand.id,
    onApplied: (ns: SetupState) => { setS(ns); refetch(); },
  };

  return (
    <DashboardLayout title={title}>
      <div className="max-w-2xl mx-auto space-y-8 pb-10">
        <Row label={t("name")}><Input className="h-12 text-base" value={s.name} onChange={(e) => patch({ name: e.target.value })} /></Row>
        <Row label={t("logo")}>
          <FileUpload image path={s.logoPath} accept="image/*" busy={busy === "logo"} label={t("uploadLogo")} onFile={onLogo} />
        </Row>
        <Row label={t("colors")}><ColorPicker value={s.colors} onChange={(colors) => patch({ colors })} /></Row>
        <Row label={t("tone")}><ToneChips value={s.tone} onChange={(tone) => patch({ tone })} /></Row>
        <Row label={t("notes")}><Textarea className="text-base" rows={3} value={notes} onChange={(e) => setNotes(e.target.value)} /></Row>
        <Button size="lg" className="h-12 px-8" disabled={busy === "save" || !s.name.trim()} onClick={onSave}>
          {busy === "save" && <Loader2 className="w-4 h-4 me-2 animate-spin" />}{t("save")}
        </Button>

        <hr />
        <DirectionPicker {...ai} />
        {s.guidelinePath && <GuidelineReader {...ai} />}

        <hr />
        <h2 className="text-2xl font-bold">{t("strategyTitle")}</h2>
        {strategy ? (
          <StrategyView content={strategy.content} />
        ) : (
          <div className="space-y-3">
            <p className="text-muted-foreground">{t("noStrategy")}</p>
            <SetupLink label={t("continueSetup")} />
          </div>
        )}
      </div>
    </DashboardLayout>
  );
};

const Row = ({ label, children }: { label: string; children: React.ReactNode }) => (
  <div className="space-y-2"><label className="text-base font-medium">{label}</label>{children}</div>
);

export default Brand;
