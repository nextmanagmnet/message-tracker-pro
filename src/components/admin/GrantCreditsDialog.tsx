import { useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { db } from "@/hooks/useModules";

const REASONS = ["plan_grant", "purchase", "adjustment"] as const;

/** Platform admin: add (or, for an adjustment, remove) Studio credits via studio_grant_credits. */
export const GrantCreditsDialog = ({
  agencyId,
  agencyName,
  onClose,
  onDone,
}: {
  agencyId: string | null;
  agencyName: string;
  onClose: () => void;
  onDone: () => void;
}) => {
  const { t } = useTranslation("admin");
  const [amount, setAmount] = useState("");
  const [reason, setReason] = useState<(typeof REASONS)[number]>("plan_grant");

  const submit = async () => {
    const n = Number(amount);
    if (!/^-?\d+$/.test(amount.trim()) || n === 0 || (reason !== "adjustment" && n < 0)) {
      return toast.error(t("customers.invalidAmount"));
    }
    const { error } = await db.rpc("studio_grant_credits", { p_agency: agencyId, p_amount: n, p_reason: reason });
    if (error) return toast.error(t("customers.grantFailed"));
    toast.success(t("customers.granted"));
    setAmount("");
    onDone();
    onClose();
  };

  return (
    <Dialog open={!!agencyId} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>
            {t("customers.grant")}: {agencyName}
          </DialogTitle>
        </DialogHeader>
        <div className="grid gap-3">
          <label className="grid gap-1 text-sm">
            {t("customers.amount")}
            <Input inputMode="numeric" value={amount} onChange={(e) => setAmount(e.target.value)} />
          </label>
          <label className="grid gap-1 text-sm">
            {t("customers.reason")}
            <select
              className="h-10 rounded-md border border-input bg-background px-3 text-sm"
              value={reason}
              onChange={(e) => setReason(e.target.value as (typeof REASONS)[number])}
            >
              {REASONS.map((r) => (
                <option key={r} value={r}>
                  {t(`customers.reasons.${r}`)}
                </option>
              ))}
            </select>
          </label>
          <p className="text-xs text-muted-foreground">{t("customers.adjustmentHint")}</p>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t("customers.cancel")}
          </Button>
          <Button onClick={submit}>{t("customers.submit")}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
};
