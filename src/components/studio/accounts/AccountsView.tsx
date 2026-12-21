import { useState } from "react";
import { useTranslation } from "react-i18next";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Info } from "lucide-react";
import { Button } from "@/components/ui/button";
import {
  AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription,
  AlertDialogFooter, AlertDialogHeader, AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { api } from "@/lib/api";
import { list } from "@/modules/studio/api";
import { cn } from "@/lib/utils";
import { Loading, NotReady } from "@/components/studio/StudioBits";
import {
  ACCOUNT_COLUMNS, PLATFORMS, STATUS_TONE, connectOutcome, visibleAccounts,
  type SocialAccount, type SocialPlatform,
} from "@/modules/studio/accounts";

const TONE_CLASS = {
  good: "bg-green-100 text-green-800", warn: "bg-amber-100 text-amber-800",
  bad: "bg-red-100 text-red-800", muted: "bg-muted text-muted-foreground",
};

export const AccountsView = ({ agencyId }: { agencyId: string }) => {
  const { t } = useTranslation("studioAccounts");
  const qc = useQueryClient();
  const [waiting, setWaiting] = useState<SocialPlatform | null>(null);
  const [busy, setBusy] = useState<SocialPlatform | null>(null);
  const [confirm, setConfirm] = useState<SocialAccount | null>(null);

  const q = useQuery({
    queryKey: ["studio-accounts", agencyId],
    queryFn: async () => {
      return visibleAccounts(await list<SocialAccount>(agencyId, "social-accounts"));
    },
  });

  const connect = async (platform: SocialPlatform) => {
    setBusy(platform);
    setWaiting(null);
    try {
      const r = await api.post<{ configured?: boolean; url?: string }>("studio/connect", { action: "start", platform, agencyId });
      if (connectOutcome(r) === "redirect") window.location.assign(r.url!);
      else setWaiting(platform);
    } catch {
      // The function answers 501 "todo" until the real flow is filled in, which is the same as waiting for approval.
      setWaiting(platform);
    } finally {
      setBusy(null);
    }
  };

  const disconnect = async () => {
    if (!confirm) return;
    const failed = await api.delete(`studio/${agencyId}/social-accounts/${confirm.id}`).then(() => false, () => true);
    setConfirm(null);
    if (failed) return void toast.error(t("disconnectFailed"));
    toast.success(t("disconnected"));
    qc.invalidateQueries({ queryKey: ["studio-accounts", agencyId] });
  };

  if (q.isLoading) return <Loading />;
  if (q.isError) return <NotReady />;

  return (
    <div className="max-w-2xl mx-auto space-y-8">
      <div className="flex gap-3 rounded-lg border bg-muted/40 p-4">
        <Info className="h-5 w-5 mt-0.5 shrink-0 text-primary" />
        <div>
          <h2 className="font-semibold">{t("explainerTitle")}</h2>
          <p className="text-muted-foreground mt-1">{t("explainer")}</p>
        </div>
      </div>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold">{t("connected")}</h2>
        {q.data!.length === 0 && <p className="text-muted-foreground">{t("none")}</p>}
        {q.data!.map((a) => (
          <div key={a.id} className="flex items-center gap-3 rounded-lg border p-3">
            {a.avatar_url
              ? <img src={a.avatar_url} alt="" className="h-10 w-10 rounded-full object-cover" />
              : <div className="h-10 w-10 rounded-full bg-muted" />}
            <div className="min-w-0 flex-1">
              <div className="font-medium truncate">{a.display_name || t("unnamed")}</div>
              <div className="text-sm text-muted-foreground">{t(`platforms.${a.platform}`)}</div>
            </div>
            <span className={cn("px-2.5 py-1 rounded-full text-sm", TONE_CLASS[STATUS_TONE[a.status]])}>
              {t(`status.${a.status}`)}
            </span>
            <Button variant="outline" size="sm" onClick={() => setConfirm(a)}>{t("disconnect")}</Button>
          </div>
        ))}
      </section>

      <section className="space-y-3">
        <h2 className="text-lg font-semibold">{t("connectTitle")}</h2>
        <div className="flex flex-wrap gap-2">
          {PLATFORMS.map((p) => (
            <Button key={p} variant="outline" disabled={busy === p} onClick={() => connect(p)}>
              {t("connect", { platform: t(`platforms.${p}`) })}
            </Button>
          ))}
        </div>
        {waiting && (
          <p role="status" className="rounded-lg bg-amber-50 text-amber-900 p-3">
            {t("waiting", { platform: t(`platforms.${waiting}`) })}
          </p>
        )}
      </section>

      <AlertDialog open={!!confirm} onOpenChange={(o) => !o && setConfirm(null)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("confirmTitle")}</AlertDialogTitle>
            <AlertDialogDescription>{t("confirmBody", { name: confirm?.display_name || t("unnamed") })}</AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{t("cancel")}</AlertDialogCancel>
            <AlertDialogAction onClick={disconnect}>{t("disconnect")}</AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
};
