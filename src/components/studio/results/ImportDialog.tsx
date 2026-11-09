import { useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Textarea } from "@/components/ui/textarea";
import { METRIC_FIELDS, buildImport, parseCsv, suggestMapping, type ImportTarget, type Mapping, type PostRef } from "@/modules/studio/results";
import { useSaveMetrics } from "./useResults";

const TARGETS: ImportTarget[] = ["post", ...METRIC_FIELDS];

export const ImportDialog = ({ agencyId, posts, open, onClose }: { agencyId: string; posts: PostRef[]; open: boolean; onClose: () => void }) => {
  const { t } = useTranslation("studioResults");
  const save = useSaveMetrics(agencyId);
  const [text, setText] = useState("");
  const [mapping, setMapping] = useState<Mapping | null>(null);

  const csv = useMemo(() => (mapping ? parseCsv(text) : []), [mapping, text]);
  const preview = useMemo(() => (mapping ? buildImport(csv, mapping, posts) : null), [mapping, csv, posts]);

  const next = () => {
    const rows = parseCsv(text);
    if (rows.length < 2) { toast.error(t("import.tooShort")); return; }
    setMapping(suggestMapping(rows[0]));
  };
  const reset = () => { setText(""); setMapping(null); onClose(); };
  const submit = async () => {
    if (!preview?.ok.length) return;
    try {
      await save.mutateAsync(preview.ok.map((r) => ({ postId: r.postId!, values: r.values, source: "import" as const })));
      toast.success(t("import.saved", { count: preview.ok.length }));
      reset();
    } catch { toast.error(t("saveFailed")); }
  };

  return (
    <Dialog open={open} onOpenChange={(o) => { if (!o) reset(); }}>
      <DialogContent className="max-w-2xl max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{t("import.title")}</DialogTitle>
          <DialogDescription>{t(mapping ? "import.mapHint" : "import.pasteHint")}</DialogDescription>
        </DialogHeader>

        {!mapping ? (
          <div className="space-y-3">
            <Textarea dir="ltr" rows={9} value={text} onChange={(e) => setText(e.target.value)} placeholder={"Title,Views,Chats\nExample post,1200,8"} className="font-mono text-sm" />
            <Button className="h-12 text-base w-full" onClick={next} disabled={!text.trim()}>{t("import.next")}</Button>
          </div>
        ) : (
          <div className="space-y-4">
            <div className="space-y-2">
              {csv[0]?.map((h, i) => (
                <div key={i} className="flex items-center gap-3">
                  <span className="flex-1 truncate text-sm font-medium" dir="auto">{h || `#${i + 1}`}</span>
                  <select aria-label={h} className="h-10 rounded-md border bg-background px-2 text-sm min-w-[10rem]"
                    value={mapping[i] ?? ""} onChange={(e) => setMapping({ ...mapping, [i]: e.target.value as ImportTarget | "" })}>
                    <option value="">{t("import.skip")}</option>
                    {TARGETS.map((x) => <option key={x} value={x}>{x === "post" ? t("import.postColumn") : t(`fields.${x}`)}</option>)}
                  </select>
                </div>
              ))}
            </div>

            {preview?.mappingError ? (
              <p className="text-sm text-destructive" role="alert">{t(`import.err.${preview.mappingError}`)}</p>
            ) : preview && (
              <div className="space-y-2">
                <p className="text-sm">{t("import.summary", { ok: preview.ok.length, bad: preview.rows.length - preview.ok.length })}</p>
                <ul className="text-sm space-y-1 max-h-48 overflow-y-auto">
                  {preview.rows.slice(0, 30).map((r) => (
                    <li key={r.line} className={r.problem ? "text-destructive" : "text-muted-foreground"}>
                      {t("import.line", { line: r.line })} — <span dir="auto">{r.postCell || "?"}</span>
                      {r.problem ? ` — ${t(`import.problem.${r.problem}`)}` : ` — ${Object.values(r.values).length} ${t("import.numbers")}`}
                    </li>
                  ))}
                </ul>
              </div>
            )}
            <div className="flex gap-2">
              <Button variant="outline" className="h-12" onClick={() => setMapping(null)}>{t("import.back")}</Button>
              <Button className="h-12 flex-1 text-base" disabled={!preview?.ok.length || save.isPending} onClick={submit}>
                {save.isPending && <Loader2 className="h-4 w-4 animate-spin me-2" />}{t("import.save")}
              </Button>
            </div>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
};
