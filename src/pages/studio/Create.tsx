import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Button } from "@/components/ui/button";
import { Loading, NotReady } from "@/components/studio/StudioBits";
import { useStudioBrand } from "@/components/studio/useStudioBrand";
import { RequestStep, type Ref } from "@/components/studio/create/RequestStep";
import { EditorStep } from "@/components/studio/create/EditorStep";
import { Gallery, type GalleryItem } from "@/components/studio/create/Gallery";
import { MotionFields } from "@/components/studio/create/MotionFields";
import { UgcResultView, VideoResult, type UgcResult } from "@/components/studio/create/MotionResult";
import { balance as fetchBalance, generateAssets, list, runStudioJob, signStudioPath, type StudioAsset } from "@/modules/studio/api";
import {
  DURATION, clampCount, clampSec, defaultDialect, parseCreateError, summarizeBatch, validateRequest,
  type Aspect, type CostRow, type CreateType, type Dialect, type Quality,
} from "@/modules/studio/create";
import type { StoryboardResult } from "@/modules/studio/video/types";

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
  const [aspect, setAspect] = useState<Aspect>("1:1");
  const [count, setCount] = useState(1);
  const [pending, setPending] = useState(0);
  const [chosen, setChosen] = useState<GalleryItem | null>(null);
  const [videoSec, setVideoSec] = useState<number>(DURATION.video.def);
  const [ugcSec, setUgcSec] = useState<number>(DURATION.ugc.def);
  const [dialect, setDialect] = useState<Dialect>(() => defaultDialect(i18n.language));
  const [characterId, setCharacterId] = useState<string | null>(null);
  const [video, setVideo] = useState<StoryboardResult | null>(null);
  const [ugc, setUgc] = useState<UgcResult | null>(null);

  const costs = useQuery({
    queryKey: ["studio-costs", agencyId],
    enabled: !!agencyId,
    queryFn: async () => (await fetchBalance(agencyId!)).costs as CostRow[],
  });
  const balance = useQuery({
    queryKey: ["studio-balance", agencyId],
    enabled: !!agencyId,
    queryFn: async () => (await fetchBalance(agencyId!)).balance,
  });

  // Recent pictures from the library; the grid refreshes after every batch.
  const recent = useQuery({
    queryKey: ["studio-recent-pictures", agencyId],
    enabled: !!agencyId,
    queryFn: async (): Promise<GalleryItem[]> => {
      const rows = await list<StudioAsset>(agencyId!, "assets", { kind: "image", limit: 12 });
      return (await Promise.all(rows.map(async (r) => ({ id: r.id, url: (await signStudioPath(r.storage_path)) ?? "" })))).filter((o) => o.url);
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
        setVideo(await runStudioJob<StoryboardResult & Record<string, unknown>>("video", {
          agencyId, brandId: brand!.id, brief: prompt.trim(), durationSec: clampSec("video", videoSec), quality,
          language: i18n.language?.startsWith("en") ? "en" : "ar",
        }));
        return;
      }
      if (type === "ugc") {
        setUgc(await runStudioJob<UgcResult & Record<string, unknown>>("ugc", {
          agencyId, brandId: brand!.id, productInfo: prompt.trim(), dialect, durationSec: clampSec("ugc", ugcSec), quality,
          characterId: characterId ?? undefined,
        }));
        return;
      }
      // One paid request per picture, sent together, so a failed one is simply not charged (its own refund).
      const requests = type === "carousel" ? 1 : clampCount(count);
      setPending(type === "carousel" ? 5 : requests);
      const results = await Promise.allSettled(Array.from({ length: requests }, () => generateAssets({
        agencyId, kind: type, quality, prompt: prompt.trim(), brandId: brand?.id,
        aspectRatio: type === "image" ? aspect : undefined,
        // ponytail: studio-generate ignores this today; the paths are uploaded and ready for when it uses references.
        referencePaths: refs.map((r) => r.path),
      })));
      const { ok, failed, firstError } = summarizeBatch(results);
      if (!ok.length) throw firstError;
      if (failed) setError(t("partialFail", { failed, total: requests }));
      await recent.refetch();
    } catch (e) {
      setError(t(ERR[parseCreateError(e)]));
    } finally {
      setBusy(false);
      setPending(0);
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

  const isPicture = type === "image" || type === "carousel";
  return (
    <DashboardLayout title={title}>
      <div className="mx-auto max-w-5xl space-y-6">
        {isPicture && <Gallery items={recent.data ?? []} pending={pending} onOpen={setChosen} />}
        <div className="sticky bottom-4 z-10">
          <RequestStep agencyId={agencyId} prompt={prompt} setPrompt={setPrompt} type={type} setType={setType}
            quality={quality} setQuality={setQuality} aspect={aspect} setAspect={setAspect} count={count} setCount={setCount}
            refs={refs} setRefs={(fn) => setRefs(fn)}
            costs={costs.data} balance={balance.data ?? null} busy={busy} error={error} onCreate={create}
            extra={(type === "video" || type === "ugc") && (
              <MotionFields agencyId={agencyId} type={type}
                durationSec={type === "video" ? videoSec : ugcSec} setDurationSec={type === "video" ? setVideoSec : setUgcSec}
                dialect={dialect} setDialect={setDialect} characterId={characterId} setCharacterId={setCharacterId} />
            )} />
        </div>
      </div>
    </DashboardLayout>
  );
};

export default Create;
