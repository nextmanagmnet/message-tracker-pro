import { useEffect, useRef, useState, type ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import { Loader2, Upload, X, Plus } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import { cn } from "@/lib/utils";
import { TONES, MAX_COMPETITORS, addCompetitor, isHex } from "@/modules/studio/setup";
import { signedUrl } from "./useStudioBrand";

export const Chip = ({ active, onClick, children }: { active?: boolean; onClick: () => void; children: ReactNode }) => (
  <button type="button" onClick={onClick} aria-pressed={!!active}
    className={cn("px-4 py-2.5 rounded-full border text-base transition-colors",
      active ? "bg-primary text-primary-foreground border-primary" : "bg-background hover:bg-muted border-border")}>
    {children}
  </button>
);

export const Loading = () => (
  <div className="max-w-2xl mx-auto space-y-4"><Skeleton className="h-10 w-1/2" /><Skeleton className="h-48 w-full" /></div>
);

/** Shown when the Studio tables don't exist or can't be read. */
export const NotReady = ({ error }: { error?: boolean }) => {
  const { t } = useTranslation("studio");
  return (
    <div className="max-w-md mx-auto text-center py-16">
      <h2 className="text-xl font-semibold">{t(error ? "loadFailed" : "notReadyTitle")}</h2>
      <p className="text-muted-foreground mt-2">{t(error ? "loadFailedBody" : "notReadyBody")}</p>
    </div>
  );
};

export const SetupLink = ({ label }: { label: string }) => (
  <Button asChild size="lg" className="h-14 px-8 text-lg"><Link to="/studio/setup">{label}</Link></Button>
);

export const ToneChips = ({ value, onChange }: { value: string; onChange: (v: string) => void }) => {
  const { t } = useTranslation("studio");
  return (
    <div className="flex flex-wrap gap-2">
      {TONES.map((k) => <Chip key={k} active={value === k} onClick={() => onChange(k)}>{t(`tones.${k}`)}</Chip>)}
    </div>
  );
};

export const ColorPicker = ({ value, onChange }: { value: string[]; onChange: (v: string[]) => void }) => {
  const { t } = useTranslation("studio");
  return (
    <div className="flex flex-wrap items-center gap-3">
      {value.map((c, i) => (
        <div key={i} className="relative">
          <input type="color" value={isHex(c) ? c : "#000000"} aria-label={t("pickColor")}
            onChange={(e) => onChange(value.map((x, j) => (j === i ? e.target.value : x)))}
            className="h-14 w-14 rounded-xl border cursor-pointer bg-background p-1" />
          {value.length > 1 && (
            <button type="button" aria-label={t("remove")} onClick={() => onChange(value.filter((_, j) => j !== i))}
              className="absolute -top-2 -end-2 rounded-full bg-background border p-0.5"><X className="w-3 h-3" /></button>
          )}
        </div>
      ))}
      {value.length < 4 && (
        <Button type="button" variant="outline" className="h-14" onClick={() => onChange([...value, "#888888"])}>
          <Plus className="w-4 h-4 me-1" />{t("addColor")}
        </Button>
      )}
    </div>
  );
};

/** File picker button with an optional image preview from a storage path. */
export const FileUpload = ({ path, accept, label, busy, image, onFile }: {
  path: string | null; accept: string; label: string; busy: boolean; image?: boolean; onFile: (f: File) => void;
}) => {
  const { t } = useTranslation("studio");
  const ref = useRef<HTMLInputElement>(null);
  const [url, setUrl] = useState<string | null>(null);
  useEffect(() => {
    let live = true;
    setUrl(null);
    if (image && path) signedUrl(path).then((u) => live && setUrl(u));
    return () => { live = false; };
  }, [path, image]);
  return (
    <div className="flex items-center gap-4">
      {image && url && <img src={url} alt="" className="h-20 w-20 rounded-xl border object-contain bg-muted" />}
      <input ref={ref} type="file" accept={accept} className="hidden"
        onChange={(e) => { const f = e.target.files?.[0]; if (f) onFile(f); e.target.value = ""; }} />
      <Button type="button" variant="outline" size="lg" disabled={busy} onClick={() => ref.current?.click()}>
        {busy ? <Loader2 className="w-4 h-4 me-2 animate-spin" /> : <Upload className="w-4 h-4 me-2" />}
        {label}
      </Button>
      {!image && path && <span className="text-sm text-muted-foreground">{t("uploaded")}</span>}
    </div>
  );
};

export const HandleChips = ({ value, onChange }: { value: string[]; onChange: (v: string[]) => void }) => {
  const { t } = useTranslation("studio");
  const [text, setText] = useState("");
  const [err, setErr] = useState<string | null>(null);
  const add = () => {
    if (!text.trim()) return;
    const r = addCompetitor(value, text);
    if (r.error) return setErr(t(`handleError.${r.error}`, { max: MAX_COMPETITORS }));
    setErr(null);
    setText("");
    onChange(r.list);
  };
  return (
    <div className="space-y-3">
      <div className="flex gap-2">
        <Input dir="ltr" value={text} placeholder="@handle" className="h-12 text-base"
          onChange={(e) => setText(e.target.value)} onKeyDown={(e) => { if (e.key === "Enter") { e.preventDefault(); add(); } }} />
        <Button type="button" size="lg" onClick={add}>{t("add")}</Button>
      </div>
      {err && <p className="text-sm text-destructive">{err}</p>}
      <div className="flex flex-wrap gap-2">
        {value.map((h) => (
          <span key={h} dir="ltr" className="inline-flex items-center gap-2 rounded-full bg-muted px-4 py-2">
            @{h}
            <button type="button" aria-label={t("remove")} onClick={() => onChange(value.filter((x) => x !== h))}><X className="w-4 h-4" /></button>
          </span>
        ))}
      </div>
    </div>
  );
};
