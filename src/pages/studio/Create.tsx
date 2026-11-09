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
import { invokeFn } from "@/components/leads/shared";
import { db } from "@/hooks/useModules";
import { costFor, parseCreateError, validateRequest, type CostRow, type CreateType, type Quality } from "@/modules/studio/create";

type Option = { id: string; url: string };
const ERR = { no_credits: "errNoCredits", daily_cap: "errDailyCap", other: "errOther" } as const;
const VALID = { too_short: "errTooShort", too_long: "errTooLong", coming_soon: "errComingSoon" } as const;

const Create = () => {
  const { t } = useTranslation("studioCreate");
  const { agencyId, loading, failed, missing, brand } = useStudioBrand();
  const [prompt, setPrompt] = useState("");
  const [type, setType] = useState<CreateType>("image");
  const [quality, setQuality] = useState<Quality>("fast");
  const [refs, setRefs] = useState<Ref[]>([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [options, setOptions] = useState<Option[]>([]);
  const [chosen, setChosen] = useState<Option | null>(null);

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
    setBusy(true);
    setError(null);
    try {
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
        costs={costs.data} balance={balance.data ?? null} busy={busy} error={error} onCreate={create} />
    </DashboardLayout>
  );
};

export default Create;
