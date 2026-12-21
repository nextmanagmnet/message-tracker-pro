import { useTranslation } from "react-i18next";
import { Skeleton } from "@/components/ui/skeleton";

export type GalleryItem = { id: string; url: string };

/** Recent pictures as a grid. While new ones are being made, `pending` placeholder tiles sit first. Clicking a picture opens it for editing. */
export const Gallery = ({ items, pending, onOpen }: { items: GalleryItem[]; pending: number; onOpen: (i: GalleryItem) => void }) => {
  const { t } = useTranslation("studioCreate");
  if (!items.length && !pending) {
    return <p className="rounded-2xl border border-dashed p-10 text-center text-muted-foreground">{t("historyEmpty")}</p>;
  }
  return (
    <section aria-label={t("historyTitle")} className="space-y-3">
      <h2 className="text-lg font-semibold">{t("historyTitle")}</h2>
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
        {Array.from({ length: pending }, (_, i) => (
          <Skeleton key={`p${i}`} role="status" aria-label={t("makingPictures")} className="aspect-square w-full rounded-2xl" />
        ))}
        {items.map((o, i) => (
          <button key={o.id} type="button" aria-label={t("openPicture", { n: i + 1 })} onClick={() => onOpen(o)}
            className="overflow-hidden rounded-2xl border bg-muted hover:ring-2 hover:ring-primary focus-visible:ring-2 focus-visible:ring-primary">
            <img src={o.url} alt="" loading="lazy" className="aspect-square w-full object-cover" />
          </button>
        ))}
      </div>
    </section>
  );
};
