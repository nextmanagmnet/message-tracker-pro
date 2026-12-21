import { useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Switch } from "@/components/ui/switch";
import { api } from "@/lib/api";
import { parsePct } from "@/modules/review";

export type StudioSettings = { reviewed: boolean; review_sample_pct: number };
// Same as the column defaults in studio_settings.
const DEFAULTS: StudioSettings = { reviewed: false, review_sample_pct: 10 };

/** Platform admin: premium review (every post checked) or a sample % of posts, per customer. Mount with a key per customer so the fields reset. */
export const StudioSettingsDialog = ({
  agencyId,
  agencyName,
  current,
  onClose,
  onDone,
}: {
  agencyId: string | null;
  agencyName: string;
  current: StudioSettings | undefined;
  onClose: () => void;
  onDone: () => void;
}) => {
  const { t } = useTranslation("admin");
  const start = current ?? DEFAULTS;
  const [reviewed, setReviewed] = useState(start.reviewed);
  const [pct, setPct] = useState(String(start.review_sample_pct));
  const [saving, setSaving] = useState(false);

  const save = async () => {
    const n = parsePct(pct);
    if (n === null) return toast.error(t("customers.invalidPct"));
    setSaving(true);
    const failed = await api.put(`studio/admin/${agencyId}/settings`, { reviewed, review_sample_pct: n }).then(() => false, () => true);
    setSaving(false);
    if (failed) return toast.error(t("customers.settingsFailed"));
    toast.success(t("customers.settingsSaved"));
    onDone();
    onClose();
  };

  return (
    <Dialog open={!!agencyId} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>
            {t("customers.studioSettings")}: {agencyName}
          </DialogTitle>
        </DialogHeader>
        <div className="grid gap-4">
          <label className="flex items-center justify-between gap-3 text-sm">
            <span>{t("customers.premiumReview")}</span>
            <Switch checked={reviewed} onCheckedChange={setReviewed} />
          </label>
          <label className="grid gap-1 text-sm">
            {t("customers.samplePct")}
            <Input inputMode="numeric" value={pct} disabled={reviewed} onChange={(e) => setPct(e.target.value)} />
          </label>
          <p className="text-xs text-muted-foreground">{t("customers.sampleHint")}</p>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t("customers.cancel")}
          </Button>
          <Button disabled={saving} onClick={save}>
            {t("customers.save")}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
};
