import { useState } from "react";
import { useTranslation } from "react-i18next";
import { Button } from "@/components/ui/button";
import { Textarea } from "@/components/ui/textarea";
import { PostPreview, type PostSpec } from "@/modules/studio/renderer";
import { Badge } from "@/components/ui/badge";
import { slaLabel, type ReviewKind } from "@/modules/review";

export type ReviewItem = {
  id: string;
  created_at: string;
  customer: string;
  kind: ReviewKind;
  title: string;
  caption: string;
  hashtags: string[];
  spec: PostSpec;
  imageUrl: string | null;
};

export function ReviewCard({
  item,
  reviewerName,
  busy,
  onDecide,
}: {
  item: ReviewItem;
  reviewerName: string;
  busy: boolean;
  onDecide: (decision: "approved" | "changes_requested", note: string) => void;
}) {
  const { t } = useTranslation("adminReview");
  const [asking, setAsking] = useState(false);
  const [note, setNote] = useState("");
  const sla = slaLabel(item.created_at);

  return (
    <div className="rounded-xl border border-border bg-card p-4 grid gap-4 md:grid-cols-[minmax(0,320px)_1fr]">
      <div className="space-y-2">
        <PostPreview spec={item.spec} className="w-full rounded-lg border border-border" />
        {item.imageUrl && (
          <img src={item.imageUrl} alt={item.title} className="w-full rounded-lg border border-border" />
        )}
      </div>
      <div className="space-y-3 min-w-0">
        <div className="flex flex-wrap items-center gap-2 text-sm">
          <span className="font-semibold">{item.customer}</span>
          <Badge variant={item.kind === "premium" ? "default" : "secondary"}>{t(`kind.${item.kind}`)}</Badge>
          <span className={sla.late ? "text-destructive" : "text-muted-foreground"}>
            {t(`sla.${sla.key}`, { n: sla.n })}
          </span>
        </div>
        <h3 className="font-medium">{item.title}</h3>
        <p className="whitespace-pre-wrap text-sm" dir="auto">{item.caption}</p>
        {item.hashtags.length > 0 && (
          <p className="text-sm text-muted-foreground" dir="auto">{item.hashtags.join(" ")}</p>
        )}
        <p className="text-xs text-muted-foreground">{t("reviewer", { name: reviewerName })}</p>
        {asking ? (
          <div className="space-y-2">
            <Textarea
              value={note}
              onChange={(e) => setNote(e.target.value)}
              maxLength={2000}
              placeholder={t("notePlaceholder")}
              aria-label={t("noteLabel")}
            />
            <div className="flex gap-2">
              <Button
                disabled={busy || !note.trim()}
                onClick={() => onDecide("changes_requested", note.trim())}
              >
                {t("sendChanges")}
              </Button>
              <Button variant="ghost" disabled={busy} onClick={() => setAsking(false)}>
                {t("cancel")}
              </Button>
            </div>
          </div>
        ) : (
          <div className="flex gap-2">
            <Button disabled={busy} onClick={() => onDecide("approved", "")}>{t("approve")}</Button>
            <Button variant="outline" disabled={busy} onClick={() => setAsking(true)}>{t("requestChanges")}</Button>
          </div>
        )}
      </div>
    </div>
  );
}
