import { useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { AlertTriangle } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import {
  formatDate, formatDelta, formatPrice, groupByReason, isLowCredit, reasonKey, thisMonth,
  type CreditCost, type CreditEntry,
} from "@/modules/studio/plan";
import type { Plan } from "./usePlanData";

type Props = {
  agencyName: string; plans: Plan[]; current: Plan | null; balance: number | null;
  entries: CreditEntry[]; costs: CreditCost[]; lastGrantAt: string | null;
};

const KINDS = ["strategy", "image", "carousel", "video", "ugc"];

export function PlanView({ agencyName, plans, current, balance, entries, costs, lastGrantAt }: Props) {
  const { t, i18n } = useTranslation("studioPlan");
  const lang = i18n.language?.startsWith("ar") ? "ar" : "en";
  const num = new Intl.NumberFormat(lang);
  const [ask, setAsk] = useState<Plan | null>(null);
  const month = groupByReason(thisMonth(entries));
  const price = (p: Plan) => (p.price_usd == null ? null : `${formatPrice(p.price_usd, lang)} ${t("perMonth")}`);
  const included = (p: Plan) =>
    p.monthly_credits ? t("includedCredits", { n: num.format(p.monthly_credits) }) : null;
  const message = ask ? t("message", { plan: ask.name, agency: agencyName }) : "";

  // ponytail: ask-to-switch only copies text, no table stores requests yet (TODO: save the request once one exists)
  const copy = async () => {
    try { await navigator.clipboard.writeText(message); toast.success(t("copied")); }
    catch { toast.error(t("copyFailed")); }
  };

  const costRows = KINDS.map((k) => ({
    kind: k,
    fast: costs.find((c) => c.kind === k && c.quality === "fast")?.credits,
    best: costs.find((c) => c.kind === k && c.quality === "best")?.credits,
  })).filter((r) => r.fast !== undefined || r.best !== undefined);

  return (
    <div className="max-w-3xl mx-auto space-y-8">
      {isLowCredit(balance, costs) && (
        <div role="alert" className="flex gap-3 rounded-lg border border-amber-300 bg-amber-50 text-amber-900 p-4">
          <AlertTriangle className="h-5 w-5 shrink-0 mt-0.5" />
          <div><p className="font-semibold">{t("lowTitle")}</p><p className="text-sm">{t("lowBody")}</p></div>
        </div>
      )}

      <div className="grid gap-4 sm:grid-cols-2">
        <section className="rounded-lg border p-5">
          <p className="text-sm text-muted-foreground">{t("currentPlan")}</p>
          {current ? (
            <>
              <p className="text-2xl font-semibold mt-1">{current.name}</p>
              {price(current) && <p className="text-muted-foreground">{price(current)}</p>}
              {included(current) && <p className="text-sm mt-2">{included(current)}</p>}
              {lastGrantAt && (
                <p className="text-sm text-muted-foreground mt-1">{t("lastGrant", { date: formatDate(lastGrantAt, lang) })}</p>
              )}
            </>
          ) : (
            <>
              <p className="text-xl font-semibold mt-1">{t("noPlanTitle")}</p>
              <p className="text-muted-foreground text-sm mt-1">{t("noPlanBody")}</p>
            </>
          )}
        </section>
        <section className="rounded-lg border p-5">
          <p className="text-sm text-muted-foreground">{t("creditsLeft")}</p>
          <p className="text-5xl font-bold mt-1 tabular-nums">{balance === null ? "—" : num.format(balance)}</p>
          <p className="text-muted-foreground text-sm mt-1">{t("creditsHint")}</p>
        </section>
      </div>

      <section>
        <h2 className="text-lg font-semibold mb-3">{t("usageTitle")}</h2>
        {month.length === 0 ? <p className="text-muted-foreground">{t("usageEmpty")}</p> : (
          <ul className="divide-y rounded-lg border">
            {month.map((g) => (
              <li key={g.reason} className="flex items-center justify-between gap-3 p-3">
                <span>{t(reasonKey(g.reason))} <span className="text-muted-foreground text-sm">({t("times", { count: g.count })})</span></span>
                <span dir="ltr" className="font-medium tabular-nums">{formatDelta(g.total, lang)}</span>
              </li>
            ))}
          </ul>
        )}
      </section>

      <section>
        <h2 className="text-lg font-semibold mb-3">{t("recentTitle")}</h2>
        {entries.length === 0 ? <p className="text-muted-foreground">{t("recentEmpty")}</p> : (
          <ul className="divide-y rounded-lg border">
            {entries.slice(0, 20).map((e) => (
              <li key={e.id} className="flex items-center justify-between gap-3 p-3">
                <span>
                  {t(reasonKey(e.reason))}
                  <span className="block text-sm text-muted-foreground">{formatDate(e.created_at, lang)}</span>
                </span>
                <span dir="ltr" className="font-medium tabular-nums">{formatDelta(e.delta, lang)}</span>
              </li>
            ))}
          </ul>
        )}
      </section>

      {costRows.length > 0 && (
        <section>
          <h2 className="text-lg font-semibold mb-3">{t("costsTitle")}</h2>
          <div className="rounded-lg border">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>{t("colWhat")}</TableHead>
                  <TableHead>{t("fast")}</TableHead>
                  <TableHead>{t("best")}</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {costRows.map((r) => (
                  <TableRow key={r.kind}>
                    <TableCell>{t(`kind.${r.kind}`)}</TableCell>
                    <TableCell className="tabular-nums">{r.fast === undefined ? "—" : num.format(r.fast)}</TableCell>
                    <TableCell className="tabular-nums">{r.best === undefined ? "—" : num.format(r.best)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </div>
        </section>
      )}

      <section>
        <h2 className="text-lg font-semibold mb-3">{t("plansTitle")}</h2>
        {plans.length === 0 ? <p className="text-muted-foreground">{t("plansEmpty")}</p> : (
          <div className="grid gap-4 sm:grid-cols-2">
            {plans.map((p) => (
              <div key={p.id} className="rounded-lg border p-5 flex flex-col gap-3">
                <div>
                  <p className="text-lg font-semibold">{p.name}</p>
                  {price(p) && <p className="text-muted-foreground">{price(p)}</p>}
                  {included(p) && <p className="text-sm mt-1">{included(p)}</p>}
                </div>
                {current?.id === p.id
                  ? <p className="text-sm font-medium text-primary">{t("current")}</p>
                  : <Button variant="outline" className="mt-auto" onClick={() => setAsk(p)}>{t("askSwitch")}</Button>}
              </div>
            ))}
          </div>
        )}
      </section>

      <Dialog open={!!ask} onOpenChange={(o) => !o && setAsk(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t("dialogTitle")}</DialogTitle>
            <DialogDescription>{t("dialogBody")}</DialogDescription>
          </DialogHeader>
          <Textarea readOnly value={message} rows={4} onFocus={(e) => e.currentTarget.select()} />
          <DialogFooter className="gap-2">
            <Button variant="outline" onClick={() => setAsk(null)}>{t("close")}</Button>
            <Button onClick={copy}>{t("copy")}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
