import { useEffect, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { Chip } from "@/components/studio/StudioBits";
import { signedUrl, type StudioBrand } from "@/components/studio/useStudioBrand";
import { db } from "@/hooks/useModules";
import { supabase } from "@/integrations/supabase/client";
import { inlineImage } from "@/modules/studio/create";
import { CANVAS_PRESETS, PostPreview, renderPostSvg, svgToPngBlob, type CanvasPreset, type PostSpec } from "@/modules/studio/renderer";

const CANVASES = Object.keys(CANVAS_PRESETS) as CanvasPreset[];
const isHex = (c: unknown): c is string => typeof c === "string" && /^#[0-9a-fA-F]{3,8}$/.test(c);

type Props = { agencyId: string; brand: StudioBrand | null; bgUrl: string; onBack: () => void };

export const EditorStep = ({ agencyId, brand, bgUrl, onBack }: Props) => {
  const { t } = useTranslation("studioCreate");
  const [headline, setHeadline] = useState("");
  const [subline, setSubline] = useState("");
  const [cta, setCta] = useState("");
  const [canvas, setCanvas] = useState<CanvasPreset>("square");
  const [bg, setBg] = useState<string | undefined>();
  const [logo, setLogo] = useState<string | undefined>();
  const [saving, setSaving] = useState(false);

  // The PNG exporter cannot load external images, so both are inlined as data: URIs up front.
  useEffect(() => {
    let live = true;
    void (async () => {
      const b = await inlineImage(bgUrl, (u) => fetch(u));
      const lp = brand?.logo_path ? await signedUrl(brand.logo_path) : null;
      const l = lp ? await inlineImage(lp, (u) => fetch(u)) : undefined;
      if (live) { setBg(b); setLogo(l); }
    })();
    return () => { live = false; };
  }, [bgUrl, brand?.logo_path]);

  const spec: PostSpec = useMemo(() => {
    const colors = Array.isArray(brand?.colors) ? (brand!.colors as unknown[]).filter(isHex) : [];
    return {
      canvas, backgroundImage: bg, background: colors[0] ?? "#222222", overlay: 0.35,
      headline: headline || " ", subline: subline || undefined, cta: cta || undefined,
      logo: logo ? { url: logo, position: "top-right" } : undefined,
      colors: { text: "#ffffff", accent: colors[1] ?? colors[0] ?? "#f59e0b", ctaText: "#ffffff" },
    };
  }, [canvas, bg, logo, headline, subline, cta, brand]);

  const save = async () => {
    setSaving(true);
    try {
      const { width, height } = CANVAS_PRESETS[canvas];
      const blob = await svgToPngBlob(renderPostSvg(spec), width, height);
      const path = `${agencyId}/final/${Date.now()}.png`;
      const up = await supabase.storage.from("studio-brand").upload(path, blob, { contentType: "image/png" });
      if (up.error) throw up.error;
      const { headline: h, subline: s, cta: c } = spec;
      const ins = await db.from("studio_assets").insert({
        agency_id: agencyId, kind: "image", storage_path: path, approved: false,
        meta: { spec: { canvas, headline: h, subline: s, cta: c } },
      });
      if (ins.error) {
        // Members may not hold INSERT on studio_assets yet: hand the picture over anyway.
        const a = document.createElement("a");
        a.href = URL.createObjectURL(blob);
        a.download = "post.png";
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
        toast.warning(t("savedLocalOnly"));
      } else toast.success(t("saved"));
    } catch {
      toast.error(t("saveFailed"));
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="max-w-2xl mx-auto space-y-6">
      <h2 className="text-xl font-semibold">{t("editTitle")}</h2>
      {!brand && (
        <p className="text-muted-foreground">{t("needBrand")}{" "}
          <Link to="/studio/setup" className="underline">{t("setupBrand")}</Link></p>
      )}
      <div className="rounded-2xl border overflow-hidden bg-muted flex justify-center">
        <PostPreview spec={spec} className="max-h-[60vh] w-auto" />
      </div>
      <div className="space-y-3">
        <Input value={headline} maxLength={80} placeholder={t("headline")} aria-label={t("headline")} className="h-14 text-lg"
          onChange={(e) => setHeadline(e.target.value)} />
        <Input value={subline} maxLength={140} placeholder={t("subline")} aria-label={t("subline")} className="h-14 text-lg"
          onChange={(e) => setSubline(e.target.value)} />
        <Input value={cta} maxLength={30} placeholder={t("cta")} aria-label={t("cta")} className="h-14 text-lg"
          onChange={(e) => setCta(e.target.value)} />
      </div>
      <div className="space-y-2">
        <p className="font-medium">{t("canvasLabel")}</p>
        <div className="flex flex-wrap gap-2">
          {CANVASES.map((c) => <Chip key={c} active={canvas === c} onClick={() => setCanvas(c)}>{t(`canvas.${c}`)}</Chip>)}
        </div>
      </div>
      <div className="flex flex-col gap-3">
        <Button size="lg" className="h-16 text-xl" disabled={saving || !headline.trim() || !bg} onClick={save}>
          {saving ? <><Loader2 className="w-5 h-5 animate-spin me-2" />{t("saving")}</> : t("savePng")}
        </Button>
        {/* TODO: wire to the posts agent's RPC once it exists; nothing is written to studio_posts from here. */}
        <Button size="lg" variant="outline" className="h-14 text-lg gap-2" disabled>
          {t("addToWeek")} <Badge variant="secondary">{t("addToWeekSoon")}</Badge>
        </Button>
        <Button variant="ghost" size="lg" onClick={onBack}>{t("back")}</Button>
      </div>
    </div>
  );
};
