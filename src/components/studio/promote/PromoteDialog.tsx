import { useState } from "react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import { useMutation } from "@tanstack/react-query";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { useAgency } from "@/hooks/useAgency";
import { useAuth } from "@/hooks/useAuth";
import { db, useModules } from "@/hooks/useModules";
import { Chip } from "@/components/studio/StudioBits";
import {
  BUDGET_MIN, DAYS_MAX, DAYS_MIN, audienceErrors, canLaunchDirectly, defaultAudience, normalizeAudience,
  parseCities, reachRange, totalSpend, validBudget, validDays,
  type PromoAudience, type PromoGender, type PromoObjective, type PromoPlatform,
} from "@/modules/studio/promote";

const PLATFORMS: PromoPlatform[] = ["tiktok", "meta"];
const GOALS: PromoObjective[] = ["messages", "traffic", "awareness"];
const GENDERS: PromoGender[] = ["all", "female", "male"];

/** Creates a REQUEST row only. Nothing here calls an ad platform or spends money. */
export function PromoteDialog({ postId, open, onOpenChange }: { postId: string; open: boolean; onOpenChange: (o: boolean) => void }) {
  const { t, i18n } = useTranslation("studioPromote");
  const { agency } = useAgency();
  const { user } = useAuth();
  const { modules } = useModules();
  const [platform, setPlatform] = useState<PromoPlatform>("meta");
  const [objective, setObjective] = useState<PromoObjective>("messages");
  const [aud, setAud] = useState<PromoAudience>(defaultAudience);
  const [citiesText, setCitiesText] = useState("");
  const [budget, setBudget] = useState(10);
  const [days, setDays] = useState(7);
  const [agreed, setAgreed] = useState(false);
  const [done, setDone] = useState(false);

  const audience = normalizeAudience({ ...aud, cities: parseCities(citiesText) });
  const errs = [
    ...audienceErrors(audience),
    ...(validBudget(budget) ? [] : ["budget"]),
    ...(validDays(days) ? [] : ["days"]),
  ];
  const total = totalSpend(budget, days);
  const reach = reachRange(budget, days, objective);
  const fmtN = (n: number) => n.toLocaleString(i18n.language);
  const money = (n: number) => `$${n.toLocaleString(i18n.language, { maximumFractionDigits: 2 })}`;

  const send = useMutation({
    mutationFn: async () => {
      if (!agency?.id || !user?.id) throw new Error("notReady");
      const { error } = await db.from("studio_promotions").insert({
        agency_id: agency.id, post_id: postId, platform, objective, audience,
        daily_budget_usd: budget, days, status: "requested", requested_by: user.id,
      });
      if (error) throw error;
    },
    onSuccess: () => setDone(true),
  });
  const canSend = errs.length === 0 && agreed && !send.isPending;

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-xl max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle className="text-2xl">{done ? t("done.title") : t("title")}</DialogTitle>
          <DialogDescription>{done ? t("done.body") : t("intro")}</DialogDescription>
        </DialogHeader>

        {done ? (
          <div className="space-y-4">
            {canLaunchDirectly(modules) && (
              <>
                <p>{t("done.direct")}</p>
                <Button asChild variant="outline" size="lg"><Link to="/campaigns/new">{t("done.open")}</Link></Button>
              </>
            )}
            <Button size="lg" className="w-full" onClick={() => onOpenChange(false)}>{t("cancel")}</Button>
          </div>
        ) : (
          <div className="space-y-6">
            <section className="space-y-2">
              <Label className="text-base">{t("platform")}</Label>
              <div className="flex flex-wrap gap-2">
                {PLATFORMS.map((p) => <Chip key={p} active={platform === p} onClick={() => setPlatform(p)}>{t(`platforms.${p}`)}</Chip>)}
              </div>
            </section>

            <section className="space-y-2">
              <Label className="text-base">{t("goal")}</Label>
              <div className="flex flex-wrap gap-2">
                {GOALS.map((g) => <Chip key={g} active={objective === g} onClick={() => setObjective(g)}>{t(`goals.${g}`)}</Chip>)}
              </div>
            </section>

            <section className="space-y-3">
              <Label className="text-base">{t("audience")}</Label>
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-1">
                  <Label htmlFor="pr-country" className="text-sm text-muted-foreground">{t("country")}</Label>
                  <Input id="pr-country" dir="ltr" maxLength={2} value={aud.country} className="h-12 text-base uppercase"
                    onChange={(e) => setAud({ ...aud, country: e.target.value })} />
                </div>
                <div className="space-y-1">
                  <Label htmlFor="pr-cities" className="text-sm text-muted-foreground">{t("cities")}</Label>
                  <Input id="pr-cities" value={citiesText} className="h-12 text-base" onChange={(e) => setCitiesText(e.target.value)} />
                </div>
                <div className="space-y-1">
                  <Label htmlFor="pr-amin" className="text-sm text-muted-foreground">{t("ageFrom")}</Label>
                  <Input id="pr-amin" type="number" min={13} max={65} value={aud.age_min} className="h-12 text-base"
                    onChange={(e) => setAud({ ...aud, age_min: Number(e.target.value) })} />
                </div>
                <div className="space-y-1">
                  <Label htmlFor="pr-amax" className="text-sm text-muted-foreground">{t("ageTo")}</Label>
                  <Input id="pr-amax" type="number" min={13} max={65} value={aud.age_max} className="h-12 text-base"
                    onChange={(e) => setAud({ ...aud, age_max: Number(e.target.value) })} />
                </div>
              </div>
              <div className="flex flex-wrap gap-2">
                {GENDERS.map((g) => <Chip key={g} active={aud.gender === g} onClick={() => setAud({ ...aud, gender: g })}>{t(`genders.${g}`)}</Chip>)}
              </div>
              {audienceErrors(audience).map((k) => (
                // Only shown once the user typed something, so an empty form isn't shouting.
                (aud.country || citiesText || k !== "country") && <p key={k} className="text-sm text-destructive">{t(`errors.${k}`)}</p>
              ))}
            </section>

            <section className="space-y-4">
              <div className="space-y-2">
                <div className="flex items-baseline justify-between">
                  <Label htmlFor="pr-budget" className="text-base">{t("budget")}</Label>
                  <span className="font-medium">{t("perDay", { amount: money(budget) })}</span>
                </div>
                <input id="pr-budget" type="range" min={BUDGET_MIN} max={100} step={1} value={Math.min(budget, 100)}
                  className="w-full h-8 accent-primary" onChange={(e) => setBudget(Number(e.target.value))} />
                <p className="text-xs text-muted-foreground">{money(BUDGET_MIN)} – {money(100)}</p>
              </div>
              <div className="space-y-2">
                <div className="flex items-baseline justify-between">
                  <Label htmlFor="pr-days" className="text-base">{t("days")}</Label>
                  <span className="font-medium">{t("daysValue", { count: days })}</span>
                </div>
                <input id="pr-days" type="range" min={DAYS_MIN} max={DAYS_MAX} step={1} value={days}
                  className="w-full h-8 accent-primary" onChange={(e) => setDays(Number(e.target.value))} />
              </div>
            </section>

            {!Number.isNaN(total) && (
              <section className="rounded-2xl border bg-muted/40 p-5 space-y-3" aria-live="polite">
                <div>
                  <p className="text-sm text-muted-foreground">{t("total")}</p>
                  <p className="text-5xl font-bold tabular-nums" dir="ltr">{money(total)}</p>
                  <p className="text-sm text-muted-foreground mt-1">{t("totalNote", { daily: money(budget), days })}</p>
                </div>
                {reach && (
                  <div className="border-t pt-3">
                    <p className="text-sm text-muted-foreground flex items-center gap-2">
                      {t("reachTitle")}
                      <span className="rounded-full border px-2 py-0.5 text-xs">{t("estimate")}</span>
                    </p>
                    <p className="text-xl font-semibold">{t("reachRange", { low: fmtN(reach.low), high: fmtN(reach.high) })}</p>
                    <p className="text-sm">{t(`reachBucket.${reach.bucket}`)}</p>
                    <p className="text-xs text-muted-foreground mt-1">{t("reachDisclaimer")}</p>
                  </div>
                )}
              </section>
            )}

            <div className="flex items-start gap-3">
              <Checkbox id="pr-consent" checked={agreed} onCheckedChange={(v) => setAgreed(v === true)} className="mt-1" />
              <Label htmlFor="pr-consent" className="text-base font-normal leading-snug">{t("consent")}</Label>
            </div>

            {send.isError && <p className="text-sm text-destructive">{t("errors.send")}</p>}
            <div className="flex gap-3">
              <Button size="lg" className="flex-1 h-14 text-lg" disabled={!canSend} onClick={() => send.mutate()}>
                {send.isPending && <Loader2 className="w-4 h-4 me-2 animate-spin" />}
                {send.isPending ? t("sending") : t("send")}
              </Button>
              <Button size="lg" variant="outline" className="h-14" onClick={() => onOpenChange(false)}>{t("cancel")}</Button>
            </div>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
