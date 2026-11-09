import { useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { METRIC_FIELDS, hasAnyValue, validateManual, type MetricField } from "@/modules/studio/results";
import { useSaveMetrics } from "./useResults";

export const AddNumbersDialog = ({ agencyId, post, onClose }: { agencyId: string; post: { id: string; title: string } | null; onClose: () => void }) => {
  const { t } = useTranslation("studioResults");
  const save = useSaveMetrics(agencyId);
  const [form, setForm] = useState<Partial<Record<MetricField, string>>>({});
  const [bad, setBad] = useState<MetricField[]>([]);

  const submit = async () => {
    if (!post) return;
    const { values, errors } = validateManual(form);
    setBad(errors);
    if (errors.length) return;
    if (!hasAnyValue(values)) { toast.error(t("add.empty")); return; }
    try {
      await save.mutateAsync([{ postId: post.id, values, source: "manual" }]);
      toast.success(t("add.saved"));
      setForm({});
      onClose();
    } catch { toast.error(t("saveFailed")); }
  };

  return (
    <Dialog open={!!post} onOpenChange={(o) => { if (!o) { setForm({}); setBad([]); onClose(); } }}>
      <DialogContent className="max-w-md">
        <DialogHeader>
          <DialogTitle>{t("add.title")}</DialogTitle>
          <DialogDescription>{post?.title || t("untitled")} — {t("add.hint")}</DialogDescription>
        </DialogHeader>
        <div className="grid grid-cols-2 gap-3">
          {METRIC_FIELDS.map((f) => (
            <div key={f} className="space-y-1">
              <Label htmlFor={`m-${f}`}>{t(`fields.${f}`)}</Label>
              <Input id={`m-${f}`} inputMode="numeric" dir="ltr" value={form[f] ?? ""} aria-invalid={bad.includes(f)}
                className={bad.includes(f) ? "border-destructive" : ""}
                onChange={(e) => setForm((s) => ({ ...s, [f]: e.target.value }))} />
              {bad.includes(f) && <p className="text-xs text-destructive">{t("add.badNumber")}</p>}
            </div>
          ))}
        </div>
        <Button className="h-12 text-base" onClick={submit} disabled={save.isPending}>
          {save.isPending && <Loader2 className="h-4 w-4 animate-spin me-2" />}{t("add.save")}
        </Button>
      </DialogContent>
    </Dialog>
  );
};
