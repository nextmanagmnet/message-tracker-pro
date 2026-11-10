import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import { Loader2 } from "lucide-react";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Button } from "@/components/ui/button";
import { Loading, NotReady } from "@/components/studio/StudioBits";
import { signedUrl, useStudioBrand } from "@/components/studio/useStudioBrand";
import { RequestStep, type Ref } from "@/components/studio/create/RequestStep";
import { EditorStep } from "@/components/studio/create/EditorStep";
import { MotionFields } from "@/components/studio/create/MotionFields";
import { UgcResultView, VideoResult, type UgcResult } from "@/components/studio/create/MotionResult";
import { invokeFn } from "@/components/leads/shared";
import { db } from "@/hooks/useModules";
import {
  DURATION, clampSec, costFor, defaultDialect, parseCreateError, validateRequest,
  type CostRow, type CreateType, type Dialect, type Quality,
} from "@/modules/studio/create";
import type { StoryboardResult } from "@/modules/studio/video/types";

type Option = { id: string; url: string };
const ERR = { no_credits: "errNoCredits", daily_cap: "errDailyCap", forbidden: "errForbidden", other: "errOther" } as const;
const VALID = { too_short: "errTooShort", too_long: "errTooLong", coming_soon: "errComingSoon" } as const;

const Create = () => {
  const { t, i18n } = useTranslation("studioCreate");
  const { agencyId, loading, failed, missing, brand } = useStudioBrand();
  const [prompt, setPrompt] = useState("");
  const [type, setType] = useState<CreateType>("image");
  const [quality, setQuality] = useState<Quality>("fast");
  const [refs, setRefs] = useState<Ref[]>([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [options, setOptions] = useState<Option[]>([]);
  const [chosen, setChosen] = useState<Option | null>(null);
  const [videoSec, setVideoSec] = useState<number>(DURATION.video.def);
  const [ugcSec, setUgcSec] = useState<number>(DURATION.ugc.def);
  const [dialect, setDialect] = useState<Dialect>(() => defaultDialect(i18n.language));
  const [characterId, setCharacterId] = useState<string | null>(null);
  const [video, setVideo] = useState<StoryboardResult | null>(null);
  const [ugc, setUgc] = useState<UgcResult | null>(null);

  const costs = useQuery({
    queryKey: ["studio-costs"],
    queryFn: async () => ((await db.from("studio_credit_costs").select("kind,quality,credits")).data ?? []) as CostRow[],
  });
  const balance = useQuery({
    queryKey: ["studio-balance", agencyId],
    enabled: !!agencyId,
    queryFn: async () => {
      const { data, error: e } = await db.rpc("studio_credit_balance", { p_agency: agencyId });
      return e ? null : (data as number);
    },
  });

  const title = t("title");
  if (loading) return <DashboardLayout title={title}><Loading /></DashboardLayout>;
  if (missing || failed || !agencyId) return <DashboardLayout title={title}><NotReady error={failed} /></DashboardLayout>;

  const create = async () => {
    const bad = validateRequest(prompt, type);
    if (bad) { setError(t(VALID[bad])); return; }
    if ((type === "video" || type === "ugc") && !brand) { setError(t("needBrand")); return; }
    setBusy(true);
    setError(null);
    try {
      if (type === "video") {
        setVideo(await invokeFn<StoryboardResult>("studio-video", {
          agencyId, brandId: brand!.id, brief: prompt.trim(), durationSec: clampSec("video", videoSec), quality,
          language: i18n.language?.startsWith("en") ? "en" : "ar",
        }));
        return;
      }
      if (type === "ugc") {
        setUgc(await invokeFn<UgcResult>("studio-ugc", {
          agencyId, brandId: brand!.id, productInfo: prompt.trim(), dialect, durationSec: clampSec("ugc", ugcSec), quality,
          characterId: characterId ?? undefined,
        }));
        return;
      }
      const res = await invokeFn<{ assets: { id: string; storage_path: string }[] }>("studio-generate", {
        agencyId, kind: type, quality, prompt: prompt.trim(), brandId: brand?.id,
        // ponytail: studio-generate ignores this today; the paths are uploaded and ready for when it uses references.
        referencePaths: refs.map((r) => r.path),
      });
      const made = (await Promise.all(res.assets.map(async (a) => ({ id: a.id, url: (await signedUrl(a.storage_path)) ?? "" })))).filter((o) => o.url);
      if (!made.length) throw new Error("no images");
      setOptions((o) => [...o, ...made]);
    } catch (e) {
      setError(t(ERR[parseCreateError(e)]));
    } finally {
      setBusy(false);
      void balance.refetch();
    }
  };

  if (chosen) {
    return (
      <DashboardLayout title={title}>
        <EditorStep agencyId={agencyId} brand={brand} bgUrl={chosen.url} onBack={() => setChosen(null)} />
      </DashboardLayout>
    );
  }

  if (video || ugc) {
    return (
      <DashboardLayout title={title}>
        <div className="max-w-3xl mx-auto space-y-6">
          <h2 className="text-xl font-semibold">{t(video ? "videoReady" : "ugcReady")}</h2>
          {video && <VideoResult result={video} />}
          {ugc && <UgcResultView result={ugc} />}
          <Button size="lg" variant="ghost" className="h-14 text-lg" onClick={() => { setVideo(null); setUgc(null); setError(null); }}>
            {t("startOver")}
          </Button>
        </div>
      </DashboardLayout>
    );
  }

  if (options.length) {
    const cost = costFor(costs.data, type, quality);
    return (
      <DashboardLayout title={title}>
        <div className="max-w-3xl mx-auto space-y-6">
          <h2 className="text-xl font-semibold">{t("pickTitle")}</h2>
          <div className="grid grid-cols-2 sm:grid-cols-3 gap-4">
            {options.map((o, i) => (
              <button key={o.id} type="button" onClick={() => setChosen(o)} aria-label={t("option", { n: i + 1 })}
                className="rounded-2xl border overflow-hidden hover:ring-2 hover:ring-primary focus-visible:ring-2 focus-visible:ring-primary">
                <img src={o.url} alt={t("option", { n: i + 1 })} className="w-full aspect-square object-cover" />
              </button>
            ))}
          </div>
          {error && <p role="alert" className="text-destructive">{error}</p>}
          <div className="flex flex-col sm:flex-row gap-3">
            <Button size="lg" variant="outline" className="h-14 text-lg" disabled={busy} onClick={create}>
              {busy ? <Loader2 className="w-5 h-5 animate-spin me-2" /> : null}
              {t("another")}{cost != null && ` · ${t("credits", { count: cost })}`}
            </Button>
            <Button size="lg" variant="ghost" className="h-14 text-lg" onClick={() => { setOptions([]); setError(null); }}>{t("startOver")}</Button>
          </div>
        </div>
      </DashboardLayout>
    );
  }

  return (
    <DashboardLayout title={title}>
      <RequestStep agencyId={agencyId} prompt={prompt} setPrompt={setPrompt} type={type} setType={setType}
        quality={quality} setQuality={setQuality} refs={refs} setRefs={(fn) => setRefs(fn)}
        costs={costs.data} balance={balance.data ?? null} busy={busy} error={error} onCreate={create}
        extra={(type === "video" || type === "ugc") && (
          <MotionFields agencyId={agencyId} type={type}
            durationSec={type === "video" ? videoSec : ugcSec} setDurationSec={type === "video" ? setVideoSec : setUgcSec}
            dialect={dialect} setDialect={setDialect} characterId={characterId} setCharacterId={setCharacterId} />
        )} />
    </DashboardLayout>
  );
};

export default Create;
