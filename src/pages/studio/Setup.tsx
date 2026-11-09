import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { useNavigate } from "react-router-dom";
import { toast } from "sonner";
import { Loader2, Sparkles } from "lucide-react";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { invokeFn } from "@/components/leads/shared";
import { db } from "@/hooks/useModules";
import { cn } from "@/lib/utils";
import {
  CATEGORIES, STEPS, emptySetup, normalizeHandle, stepValid, type BrandMode, type SetupState,
} from "@/modules/studio/setup";
import { StrategyView } from "@/components/studio/StrategyView";
import {
  Chip, ColorPicker, FileUpload, HandleChips, Loading, NotReady, ToneChips,
} from "@/components/studio/StudioBits";
import {
  fromBrand, saveBrandRow, toRow, uploadBrandFile, useStudioBrand, type StudioStrategy,
} from "@/components/studio/useStudioBrand";
import { DirectionPicker } from "@/components/studio/brandai/DirectionPicker";
import { GuidelineReader } from "@/components/studio/brandai/GuidelineReader";
import { withBrandFonts } from "@/modules/studio/brandai";

const Setup = () => {
  const { t } = useTranslation("studioSetup");
  const nav = useNavigate();
  const { agencyId, loading, failed, missing, brand, strategy, refetch } = useStudioBrand();
  const [s, setS] = useState<SetupState>(emptySetup);
  const [step, setStep] = useState(0);
  const [brandId, setBrandId] = useState<string | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const [result, setResult] = useState<Record<string, unknown> | null>(null);
  const [fonts, setFonts] = useState<unknown>(null); // studio_brands.fonts: {setup, brand}; kept so later saves do not drop {brand}
  const init = useRef(false);

  // Resume a half-done setup once, when the saved brand arrives.
  useEffect(() => {
    if (loading || init.current) return;
    init.current = true;
    if (brand) {
      setBrandId(brand.id);
      setS(fromBrand(brand));
      setFonts(brand.fonts);
      if (strategy && brand.status === "draft") setResult(strategy.content);
    }
  }, [loading, brand, strategy]);

  if (loading) return <DashboardLayout title={t("title")}><Loading /></DashboardLayout>;
  if (missing || failed || !agencyId) return <DashboardLayout title={t("title")}><NotReady error={failed} /></DashboardLayout>;

  const id = STEPS[step];
  const patch = (p: Partial<SetupState>) => setS((x) => ({ ...x, ...p }));

  const save = async (state = s, extra: Record<string, unknown> = {}) => {
    const bid = await saveBrandRow(agencyId, brandId, state, { ...withBrandFonts(fonts, toRow(state)), ...extra });
    setBrandId(bid);
    return bid;
  };

  const next = async () => {
    setBusy("save");
    try {
      await save();
      setStep(step + 1);
    } catch {
      toast.error(t("saveFailed"));
    } finally {
      setBusy(null);
    }
  };

  const upload = async (file: File, kind: "logo" | "guideline") => {
    setBusy(kind);
    try {
      const bid = brandId ?? (await save());
      const path = await uploadBrandFile(agencyId, bid, file, kind);
      const state = kind === "logo" ? { ...s, logoPath: path } : { ...s, guidelinePath: path };
      setS(state);
      await save(state);
    } catch {
      toast.error(t("uploadFailed"));
    } finally {
      setBusy(null);
    }
  };

  const make = async () => {
    setBusy("strategy");
    const started = Date.now();
    try {
      const bid = await save();
      const res = await invokeFn<Record<string, unknown>>("studio-strategy", {
        agencyId, brandId: bid,
        businessInfo: {
          category: s.category, description: s.description.trim(),
          ...(normalizeHandle(s.instagram) ? { instagramHandle: normalizeHandle(s.instagram) } : {}),
        },
        competitors: s.competitors,
      });
      const content = (res.strategy as Record<string, unknown> | undefined) ?? res;
      setResult(content);
      // If the function did not store it itself, keep a copy so the Brand page can show it.
      const latest = await db.from("studio_strategies").select("created_at").eq("brand_id", bid)
        .order("created_at", { ascending: false }).limit(1);
      const last = latest.data?.[0]?.created_at ? new Date(latest.data[0].created_at).getTime() : 0;
      if (!latest.error && last < started - 5000) {
        await db.from("studio_strategies").insert({ agency_id: agencyId, brand_id: bid, content });
      }
    } catch {
      toast.error(t("strategyFailed"));
    } finally {
      setBusy(null);
    }
  };

  const finish = async () => {
    setBusy("finish");
    try {
      await save(s, { status: "ready" });
      await refetch();
      toast.success(t("done"));
      nav("/studio");
    } catch {
      toast.error(t("saveFailed"));
      setBusy(null);
    }
  };

  const ai = {
    agencyId, brandId, state: s, fonts, ensureBrand: () => save(),
    onApplied: (ns: SetupState, f: unknown) => { setS(ns); setFonts(f); },
  };
  const modes: BrandMode[] = ["keep", "guideline", "make"];
  const strat: StudioStrategy | null = result ? { id: "", content: result, created_at: "" } : null;

  return (
    <DashboardLayout title={t("title")}>
      <div className="max-w-2xl mx-auto space-y-8 pb-10">
        <div className="flex justify-center gap-2" aria-label={t("progress", { n: step + 1, total: STEPS.length })}>
          {STEPS.map((k, i) => (
            <span key={k} className={cn("h-3 rounded-full transition-all", i === step ? "w-8 bg-primary" : i < step ? "w-3 bg-primary/60" : "w-3 bg-muted")} />
          ))}
        </div>

        <h2 className="text-2xl font-bold text-center">{t(`${id}.title`)}</h2>

        {id === "business" && (
          <div className="space-y-6">
            <Field label={t("business.name")}>
              <Input className="h-12 text-base" value={s.name} onChange={(e) => patch({ name: e.target.value })} />
            </Field>
            <Field label={t("business.category")}>
              <div className="flex flex-wrap gap-2">
                {CATEGORIES.map((c) => <Chip key={c} active={s.category === c} onClick={() => patch({ category: c })}>{t(`categories.${c}`)}</Chip>)}
              </div>
            </Field>
            <Field label={t("business.description")}>
              <Textarea className="text-base" rows={3} value={s.description} placeholder={t("business.descriptionHint")}
                onChange={(e) => patch({ description: e.target.value })} />
            </Field>
            <Field label={t("business.instagram")}>
              <Input dir="ltr" className="h-12 text-base" placeholder="@handle" value={s.instagram}
                onChange={(e) => patch({ instagram: e.target.value })} />
              {s.instagram.trim() && !normalizeHandle(s.instagram) && <p className="text-sm text-destructive mt-1">{t("business.instagramBad")}</p>}
            </Field>
          </div>
        )}

        {id === "brand" && (
          <div className="space-y-6">
            <div className="grid gap-3">
              {modes.map((m) => (
                <button key={m} type="button" onClick={() => patch({ mode: m })}
                  className={cn("text-start rounded-2xl border p-4 transition-colors", s.mode === m ? "border-primary bg-primary/5" : "hover:bg-muted")}>
                  <div className="text-lg font-semibold">{t(`brand.${m}`)}</div>
                  <div className="text-muted-foreground">{t(`brand.${m}Hint`)}</div>
                </button>
              ))}
            </div>
            {s.mode === "keep" && (
              <div className="space-y-6">
                <Field label={t("brand.logo")}>
                  <FileUpload image path={s.logoPath} accept="image/*" busy={busy === "logo"} label={t("brand.uploadLogo")} onFile={(f) => upload(f, "logo")} />
                </Field>
                <Field label={t("brand.colors")}><ColorPicker value={s.colors} onChange={(colors) => patch({ colors })} /></Field>
                <Field label={t("brand.tone")}><ToneChips value={s.tone} onChange={(tone) => patch({ tone })} /></Field>
              </div>
            )}
            {s.mode === "guideline" && (
              <div className="space-y-4">
                <FileUpload path={s.guidelinePath} accept="application/pdf" busy={busy === "guideline"} label={t("brand.uploadPdf")} onFile={(f) => upload(f, "guideline")} />
                <GuidelineReader {...ai} />
              </div>
            )}
            {s.mode === "make" && (
              <div className="space-y-3">
                <Field label={t("brand.vibe")}>
                  <Textarea className="text-base" rows={3} value={s.vibe} placeholder={t("brand.vibeHint")} onChange={(e) => patch({ vibe: e.target.value })} />
                </Field>
                <DirectionPicker {...ai} />
              </div>
            )}
          </div>
        )}

        {id === "competitors" && (
          <div className="space-y-3">
            <p className="text-center text-muted-foreground">{t("competitors.hint")}</p>
            <HandleChips value={s.competitors} onChange={(competitors) => patch({ competitors })} />
          </div>
        )}

        {id === "strategy" && (
          <div className="space-y-6">
            {!strat ? (
              <div className="text-center space-y-4 py-6">
                <p className="text-muted-foreground">{t("strategy.intro")}</p>
                <Button size="lg" className="h-16 px-10 text-xl" disabled={busy === "strategy" || !stepValid("strategy", s)} onClick={make}>
                  {busy === "strategy" ? <Loader2 className="w-5 h-5 me-2 animate-spin" /> : <Sparkles className="w-5 h-5 me-2" />}
                  {busy === "strategy" ? t("strategy.making") : t("strategy.make")}
                </Button>
              </div>
            ) : (
              <>
                <StrategyView content={strat.content} />
                <div className="flex flex-col sm:flex-row gap-3">
                  <Button size="lg" className="h-14 flex-1 text-lg" disabled={busy === "finish"} onClick={finish}>
                    {busy === "finish" && <Loader2 className="w-4 h-4 me-2 animate-spin" />}{t("strategy.looksGood")}
                  </Button>
                  <Button size="lg" variant="outline" className="h-14" disabled={busy === "strategy"} onClick={make}>
                    {busy === "strategy" && <Loader2 className="w-4 h-4 me-2 animate-spin" />}{t("strategy.again")}
                  </Button>
                </div>
              </>
            )}
          </div>
        )}

        <div className="flex justify-between gap-3 pt-2">
          <Button variant="ghost" size="lg" disabled={step === 0 || !!busy} onClick={() => setStep(step - 1)}>{t("back")}</Button>
          {step < STEPS.length - 1 && (
            <Button size="lg" className="h-12 px-8 text-base" disabled={!stepValid(id, s) || !!busy} onClick={next}>
              {busy === "save" && <Loader2 className="w-4 h-4 me-2 animate-spin" />}
              {id === "competitors" && s.competitors.length === 0 ? t("skip") : t("next")}
            </Button>
          )}
        </div>
      </div>
    </DashboardLayout>
  );
};

const Field = ({ label, children }: { label: string; children: React.ReactNode }) => (
  <div className="space-y-2"><label className="text-base font-medium">{label}</label>{children}</div>
);

export default Setup;
