import { useEffect, useRef, useState, type ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { ImagePlus, Loader2, Mic, Square, X } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { Badge } from "@/components/ui/badge";
import { Chip } from "@/components/studio/StudioBits";
import { uploadStudioFile } from "@/modules/studio/api";
import {
  MAX_COUNT, MAX_PROMPT, MAX_REFS, canAfford, checkUpload, costFor, typeEnabled,
  type Aspect, type CostRow, type CreateType, type Quality,
} from "@/modules/studio/create";

export type Ref = { path: string; preview: string };
const TYPES: CreateType[] = ["image", "carousel", "video", "ugc"];
const ASPECT_KEYS: [Aspect, string][] = [["1:1", "square"], ["4:5", "tall"], ["9:16", "story"], ["16:9", "wide"]];

// Browser speech recognition is not in the TS DOM lib and is missing in some browsers.
type Recognizer = {
  lang: string; interimResults: boolean; continuous: boolean; onresult: ((e: any) => void) | null; // eslint-disable-line @typescript-eslint/no-explicit-any
  onend: (() => void) | null; onerror: (() => void) | null; start(): void; stop(): void;
};
const getRecognizer = (): (new () => Recognizer) | null => {
  const w = window as unknown as { SpeechRecognition?: new () => Recognizer; webkitSpeechRecognition?: new () => Recognizer };
  return w.SpeechRecognition ?? w.webkitSpeechRecognition ?? null;
};

type Props = {
  agencyId: string;
  prompt: string; setPrompt: (v: string) => void;
  type: CreateType; setType: (v: CreateType) => void;
  quality: Quality; setQuality: (v: Quality) => void;
  aspect: Aspect; setAspect: (v: Aspect) => void;
  count: number; setCount: (v: number) => void;
  refs: Ref[]; setRefs: (fn: (r: Ref[]) => Ref[]) => void;
  costs: CostRow[] | undefined; balance: number | null;
  busy: boolean; error: string | null; onCreate: () => void;
  /** Type-specific inputs (video length, dialect, presenter), shown under the type picker. */
  extra?: ReactNode;
};

export const RequestStep = (p: Props) => {
  const { t, i18n } = useTranslation("studioCreate");
  const [listening, setListening] = useState(false);
  const [uploading, setUploading] = useState(false);
  const rec = useRef<Recognizer | null>(null);
  const SR = getRecognizer();
  useEffect(() => () => rec.current?.stop(), []);

  const toggleMic = () => {
    if (!SR) return;
    if (listening) { rec.current?.stop(); return; }
    const r = new SR();
    r.lang = i18n.language?.startsWith("ar") ? "ar-SA" : "en-US";
    r.interimResults = false;
    r.continuous = false;
    const base = p.prompt;
    r.onresult = (e) => {
      const said = Array.from(e.results as ArrayLike<{ 0: { transcript: string } }>).map((x) => x[0].transcript).join(" ");
      p.setPrompt(`${base}${base && !base.endsWith(" ") ? " " : ""}${said}`.slice(0, MAX_PROMPT));
    };
    r.onend = () => setListening(false);
    r.onerror = () => setListening(false);
    rec.current = r;
    setListening(true);
    r.start();
  };

  const addFiles = async (files: FileList | null) => {
    if (!files) return;
    setUploading(true);
    let count = p.refs.length;
    for (const f of Array.from(files)) {
      const bad = checkUpload(f, count);
      if (bad) { toast.error(t(`uploadErr.${bad}`)); if (bad === "max") break; continue; }
      let path: string;
      try { path = await uploadStudioFile(p.agencyId, f); } catch { toast.error(t("uploadFailed")); continue; }
      count++;
      p.setRefs((r) => [...r, { path, preview: URL.createObjectURL(f) }]);
    }
    setUploading(false);
  };

  const unit = costFor(p.costs, p.type, p.quality);
  // Each picture is its own paid request, so the price is per picture times how many were asked for.
  const cost = unit != null && p.type === "image" ? unit * p.count : unit;
  const ok = canAfford(p.balance, cost);
  const isUgc = p.type === "ugc";
  const motion = isUgc || p.type === "video";
  const canCreate = typeEnabled(p.type) && p.prompt.trim().length > 0 && !p.busy && ok;

  return (
    <div className="space-y-4 rounded-2xl border bg-card p-4 shadow-sm">
      {!motion && p.refs.length > 0 && (
        <div className="flex flex-wrap gap-3">
          {p.refs.map((r) => (
            <div key={r.path} className="relative">
              <img src={r.preview} alt="" className="h-16 w-16 rounded-xl object-cover border" />
              <button type="button" aria-label={t("removePhoto")} onClick={() => p.setRefs((l) => l.filter((x) => x.path !== r.path))}
                className="absolute -top-2 -end-2 rounded-full bg-background border p-0.5"><X className="w-3 h-3" /></button>
            </div>
          ))}
        </div>
      )}

      <Textarea value={p.prompt} maxLength={MAX_PROMPT} rows={3} className="text-lg"
        aria-label={t(isUgc ? "productLabel" : "promptLabel")}
        placeholder={t(isUgc ? "productPlaceholder" : "promptPlaceholder")} onChange={(e) => p.setPrompt(e.target.value)} />

      <div className="flex flex-wrap gap-2" role="group" aria-label={t("typeLabel")}>
        {TYPES.map((k) => (
          <button key={k} type="button" disabled={!typeEnabled(k)} aria-pressed={p.type === k} onClick={() => p.setType(k)}
            className={`px-4 py-2 rounded-full border text-base flex items-center gap-2 disabled:opacity-60 ${
              p.type === k ? "bg-primary text-primary-foreground border-primary" : "bg-background hover:bg-muted border-border"}`}>
            {t(`types.${k}`)}
            {!typeEnabled(k) && <Badge variant="secondary">{t("comingSoon")}</Badge>}
          </button>
        ))}
      </div>

      {p.extra}

      <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
        <div className="flex flex-wrap items-center gap-2" role="group" aria-label={t("qualityLabel")}>
          {(["fast", "best"] as Quality[]).map((q) => {
            const c = costFor(p.costs, p.type, q);
            return (
              <Chip key={q} active={p.quality === q} onClick={() => p.setQuality(q)}>
                {t(`quality.${q}`)}{c != null && <span className="ms-2 opacity-80">{t("credits", { count: c })}</span>}
              </Chip>
            );
          })}
        </div>

        {p.type === "image" && (
          <div className="flex flex-wrap items-center gap-2" role="group" aria-label={t("aspectLabel")}>
            {ASPECT_KEYS.map(([ratio, key]) => (
              <Chip key={ratio} active={p.aspect === ratio} onClick={() => p.setAspect(ratio)}>{t(`aspects.${key}`)}</Chip>
            ))}
          </div>
        )}

        {p.type === "image" && (
          <div className="flex items-center gap-2" role="group" aria-label={t("countLabel")}>
            {Array.from({ length: MAX_COUNT }, (_, i) => i + 1).map((n) => (
              <Chip key={n} active={p.count === n} onClick={() => p.setCount(n)}>{n}</Chip>
            ))}
          </div>
        )}
      </div>

      <div className="flex flex-wrap items-center gap-3">
        {/* Video and person-video functions take no reference photos. */}
        {!motion && p.refs.length < MAX_REFS && (
          <label className="h-12 px-4 rounded-xl border border-dashed flex items-center gap-2 cursor-pointer hover:bg-muted" title={t("refsLabel")}>
            {uploading ? <Loader2 className="w-5 h-5 animate-spin" /> : <ImagePlus className="w-5 h-5" />}
            <span>{t("addPhoto")}</span>
            <input type="file" accept="image/png,image/jpeg,image/webp" multiple className="sr-only" disabled={uploading}
              onChange={(e) => { void addFiles(e.target.files); e.target.value = ""; }} />
          </label>
        )}
        {SR && (
          <Button type="button" variant="outline" onClick={toggleMic} className="h-12 gap-2">
            {listening ? <Square className="w-5 h-5" /> : <Mic className="w-5 h-5" />}
            {listening ? t("stopSpeak") : t("speak")}
          </Button>
        )}
        {p.balance != null && <p className="text-sm text-muted-foreground ms-auto">{t("balance", { count: p.balance })}</p>}
      </div>

      {!ok && <p role="alert" className="text-destructive">{t("notEnough")}</p>}
      {p.error && <p role="alert" className="text-destructive text-base">{p.error}</p>}
      <Button size="lg" className="w-full h-14 text-lg" disabled={!canCreate} onClick={p.onCreate}>
        {p.busy ? <><Loader2 className="w-5 h-5 animate-spin me-2" />{t("creating")}</> : <>{t("create")}{cost != null && ` · ${t("credits", { count: cost })}`}</>}
      </Button>
    </div>
  );
};
