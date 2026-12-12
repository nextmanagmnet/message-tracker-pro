import { useEffect, useRef, useState } from "react";
import { useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ApiError, invokeFn } from "@/components/leads/shared";

/** Pay into the wallet with Whish Pay: opens Whish's payment page, then re-checks the payment on return (?whish=id). */
export function WhishPay({ clientId, currency, onCredited }: { clientId: string; currency: string; onCredited: () => void }) {
  const { t } = useTranslation("wallet");
  const [params, setParams] = useSearchParams();
  const [amount, setAmount] = useState("");
  const [busy, setBusy] = useState(false);
  const checked = useRef<string | null>(null);

  const returned = params.get("whish");
  useEffect(() => {
    if (!returned || checked.current === returned) return;
    checked.current = returned;
    invokeFn<{ status: string | null }>("wallet", { action: "whish-check", clientId, externalId: returned })
      .then(({ status }) => {
        if (status === "success") {
          toast.success(t("whish.paid"));
          onCredited();
        } else if (status === "failed") toast.error(t("whish.failed"));
        else toast.info(t("whish.pending"));
      })
      .catch(() => toast.error(t("whish.checkFailed")))
      .finally(() => setParams((p) => (p.delete("whish"), p), { replace: true }));
  }, [returned, clientId, onCredited, setParams, t]);

  if (currency !== "USD" && currency !== "LBP") return null;

  const pay = async () => {
    setBusy(true);
    try {
      const { collectUrl } = await invokeFn<{ collectUrl: string }>("wallet", {
        action: "whish-checkout",
        clientId,
        amount: Number(amount),
      });
      window.location.assign(collectUrl);
    } catch (e) {
      toast.error(e instanceof ApiError ? e.message : t("whish.startFailed"));
      setBusy(false);
    }
  };

  return (
    <form
      className="space-y-2 border-t border-border pt-3"
      onSubmit={(e) => {
        e.preventDefault();
        void pay();
      }}
    >
      <label htmlFor="whish-amount" className="text-sm font-medium text-foreground">
        {t("whish.title")}
      </label>
      <div className="flex gap-2">
        <Input
          id="whish-amount"
          type="number"
          inputMode="decimal"
          min={currency === "LBP" ? 1000 : 1}
          step={currency === "LBP" ? 1 : 0.01}
          placeholder={currency}
          value={amount}
          onChange={(e) => setAmount(e.target.value)}
          dir="ltr"
          required
        />
        <Button type="submit" disabled={busy || !amount}>
          {busy && <Loader2 className="h-4 w-4 animate-spin" />} {t("whish.pay")}
        </Button>
      </div>
      <p className="text-xs text-muted-foreground">{t("whish.hint")}</p>
    </form>
  );
}
