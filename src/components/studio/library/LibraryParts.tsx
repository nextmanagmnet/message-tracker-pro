import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { Check, Download, Film, Layers, Loader2, Megaphone } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { cn } from "@/lib/utils";
import { downloadName, isVideo, type Asset, type Card } from "@/modules/studio/library";
import { getAssetUrl, useAssetUrl } from "./useAssetUrl";

/** Image or video preview; the URL is requested only when this is about to be on screen. */
function Media({ asset, controls, className }: { asset: Asset; controls?: boolean; className?: string }) {
  const { t } = useTranslation("studioLibrary");
  const ref = useRef<HTMLDivElement>(null);
  const [seen, setSeen] = useState(!!controls);
  useEffect(() => {
    if (seen || !ref.current) return;
    if (typeof IntersectionObserver === "undefined") { setSeen(true); return; }
    const o = new IntersectionObserver((e) => {
      if (e.some((x) => x.isIntersecting)) { setSeen(true); o.disconnect(); }
    }, { rootMargin: "200px" });
    o.observe(ref.current);
    return () => o.disconnect();
  }, [seen]);
  const { url, failed } = useAssetUrl(asset.storage_path, seen);
  const video = isVideo(asset);
  return (
    <div ref={ref} className={cn("bg-muted flex items-center justify-center overflow-hidden", className)}>
      {failed ? <span className="text-sm text-muted-foreground p-2 text-center">{t("previewFailed")}</span>
        : !url ? <Loader2 className="h-5 w-5 animate-spin text-muted-foreground" />
        : video ? <video src={url} controls={controls} muted={!controls} preload="metadata" playsInline className="w-full h-full object-contain" />
        : <img src={url} alt="" loading="lazy" className="w-full h-full object-contain" />}
    </div>
  );
}

export function LibraryCard({ card, onOpen }: { card: Card; onOpen: () => void }) {
  const { t } = useTranslation("studioLibrary");
  const first = card.assets[0];
  return (
    <button type="button" onClick={onOpen}
      className="text-start rounded-lg border bg-card overflow-hidden focus:outline-none focus-visible:ring-2 focus-visible:ring-ring">
      <div className="relative">
        <Media asset={first} className="aspect-square w-full" />
        <span className="absolute top-2 start-2 inline-flex items-center gap-1 rounded-full bg-background/90 px-2 py-1 text-xs">
          {card.kind === "carousel" ? <Layers className="h-3 w-3" /> : isVideo(first) ? <Film className="h-3 w-3" /> : null}
          {t(`kinds.${card.kind}`, { defaultValue: card.kind })}
          {card.assets.length > 1 && ` · ${card.assets.length}`}
        </span>
        {card.approved && (
          <span className="absolute top-2 end-2 inline-flex items-center gap-1 rounded-full bg-primary text-primary-foreground px-2 py-1 text-xs">
            <Check className="h-3 w-3" />{t("approved")}
          </span>
        )}
      </div>
      <div className="p-2 text-sm text-muted-foreground">{new Date(card.created_at).toLocaleDateString()}</div>
    </button>
  );
}

export function LibraryViewer({ card, busy, onClose, onApprove, onPromote }: {
  card: Card | null; busy: boolean; onClose: () => void; onApprove: (ids: string[], value: boolean) => void;
  onPromote: (assetId: string) => void;
}) {
  const { t } = useTranslation("studioLibrary");
  const [i, setI] = useState(0);
  const [dl, setDl] = useState(false);
  useEffect(() => setI(0), [card?.key]);
  const asset = card?.assets[Math.min(i, (card?.assets.length ?? 1) - 1)];

  const download = async () => {
    if (!card || !asset) return;
    setDl(true);
    try {
      const url = await getAssetUrl(asset.storage_path, downloadName(asset, card.assets.length > 1 ? i + 1 : undefined));
      if (url) window.location.assign(url);
    } finally { setDl(false); }
  };

  return (
    <Dialog open={!!card} onOpenChange={(o) => { if (!o) onClose(); }}>
      <DialogContent className="max-w-3xl max-h-[95vh] overflow-y-auto">
        {card && asset && (
          <>
            <DialogHeader>
              <DialogTitle>{t(`kinds.${card.kind}`, { defaultValue: card.kind })}</DialogTitle>
              <DialogDescription>{new Date(card.created_at).toLocaleString()}</DialogDescription>
            </DialogHeader>
            <Media key={asset.id} asset={asset} controls className="w-full max-h-[60vh] min-h-48" />
            {card.assets.length > 1 && (
              <div className="flex gap-2 overflow-x-auto pb-1" role="tablist" aria-label={t("slides")}>
                {card.assets.map((a, n) => (
                  <button key={a.id} type="button" role="tab" aria-selected={n === i} aria-label={t("slideN", { n: n + 1 })}
                    onClick={() => setI(n)}
                    className={cn("shrink-0 h-16 w-16 rounded border-2 overflow-hidden", n === i ? "border-primary" : "border-transparent")}>
                    <Media asset={a} className="h-full w-full" />
                  </button>
                ))}
              </div>
            )}
            <div className="flex flex-wrap gap-2">
              <Button size="lg" variant={card.approved ? "outline" : "default"} disabled={busy}
                onClick={() => onApprove(card.assets.map((a) => a.id), !card.approved)}>
                {busy ? <Loader2 className="h-4 w-4 animate-spin me-2" /> : <Check className="h-4 w-4 me-2" />}
                {card.approved ? t("unapprove") : t("approve")}
              </Button>
              <Button size="lg" variant="outline" disabled={dl} onClick={download}>
                {dl ? <Loader2 className="h-4 w-4 animate-spin me-2" /> : <Download className="h-4 w-4 me-2" />}
                {t("download")}
              </Button>
              {!isVideo(asset) && (
                <Button size="lg" variant="outline" disabled={busy} onClick={() => onPromote(asset.id)}>
                  <Megaphone className="h-4 w-4 me-2" />{t("promote")}
                </Button>
              )}
            </div>
          </>
        )}
      </DialogContent>
    </Dialog>
  );
}
