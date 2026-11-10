import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { ReviewCard, type ReviewItem } from "@/components/admin/review/ReviewCard";
import { useAuth } from "@/hooks/useAuth";
import { db } from "@/hooks/useModules";
import { supabase } from "@/integrations/supabase/client";
import { Button } from "@/components/ui/button";
import {
  estimateHours,
  filterQueue,
  nextId,
  orderQueue,
  REVIEW_HOURS_PER_PREMIUM_CUSTOMER_PER_MONTH,
  slaLabel,
  type ReviewFilter,
} from "@/modules/review";

const BUCKET = "studio-brand";
const FILTERS: ReviewFilter[] = ["all", "premium", "sample"];
const sign = async (path: string | null | undefined) =>
  path ? ((await supabase.storage.from(BUCKET).createSignedUrl(path, 3600)).data?.signedUrl ?? null) : null;

async function loadQueue(): Promise<ReviewItem[]> {
  const r = await db.from("studio_reviews").select("id,agency_id,post_id,created_at").eq("status", "pending");
  if (r.error) throw r.error;
  const rows = orderQueue((r.data ?? []) as { id: string; agency_id: string; post_id: string; created_at: string }[]);
  if (!rows.length) return [];
  const agencyIds = [...new Set(rows.map((x) => x.agency_id))];
  const [p, a, st] = await Promise.all([
    db.from("studio_posts").select("id,brand_id,title,caption,hashtags,headline,cta,asset_ids").in("id", rows.map((x) => x.post_id)),
    db.from("agencies").select("id,name").in("id", agencyIds),
    db.from("studio_settings").select("agency_id,reviewed").in("agency_id", agencyIds),
  ]);
  // ponytail: kind = the customer's current setting, not the reason at queue time; store a reason column if that ever matters.
  const premium = new Set(((st.data ?? []) as { agency_id: string; reviewed: boolean }[]).filter((x) => x.reviewed).map((x) => x.agency_id));
  type Post = { id: string; brand_id: string; title: string; caption: string; hashtags: string[]; headline: string; cta: string; asset_ids: string[] };
  const posts = new Map<string, Post>(((p.data ?? []) as Post[]).map((x) => [x.id, x]));
  const names = new Map<string, string>(((a.data ?? []) as { id: string; name: string }[]).map((x) => [x.id, x.name]));
  const brandIds = [...new Set([...posts.values()].map((x) => x.brand_id))];
  const assetIds = [...new Set([...posts.values()].flatMap((x) => x.asset_ids ?? []))];
  const [b, s] = await Promise.all([
    brandIds.length ? db.from("studio_brands").select("id,colors,logo_path").in("id", brandIds) : { data: [] },
    assetIds.length ? db.from("studio_assets").select("id,storage_path").in("id", assetIds) : { data: [] },
  ]);
  const brands = new Map<string, { colors: unknown; logo_path: string | null }>(
    ((b.data ?? []) as { id: string; colors: unknown; logo_path: string | null }[]).map((x) => [x.id, x]),
  );
  const assets = new Map<string, string>(((s.data ?? []) as { id: string; storage_path: string }[]).map((x) => [x.id, x.storage_path]));

  return Promise.all(
    rows.flatMap((row) => {
      const post = posts.get(row.post_id);
      if (!post) return [];
      return [(async () => {
        const brand = brands.get(post.brand_id);
        const colors = Array.isArray(brand?.colors) ? (brand!.colors as string[]) : [];
        const [imageUrl, logoUrl] = await Promise.all([sign(assets.get(post.asset_ids?.[0] ?? "")), sign(brand?.logo_path)]);
        const item: ReviewItem = {
          id: row.id,
          created_at: row.created_at,
          customer: names.get(row.agency_id) ?? "",
          kind: premium.has(row.agency_id) ? "premium" : "sample",
          title: post.title,
          caption: post.caption,
          hashtags: post.hashtags ?? [],
          imageUrl,
          spec: {
            headline: post.headline || post.title || " ",
            cta: post.cta || undefined,
            backgroundImage: imageUrl ?? undefined,
            background: colors[0] ?? "#1f2937",
            overlay: imageUrl ? 0.35 : 0,
            colors: colors[1] ? { accent: colors[1] } : undefined,
            logo: logoUrl ? { url: logoUrl } : undefined,
          },
        };
        return item;
      })()];
    }),
  );
}

const Review = () => {
  const { t } = useTranslation("adminReview");
  const qc = useQueryClient();
  const { profile, user } = useAuth();
  const [busyId, setBusyId] = useState<string | null>(null);
  const [filter, setFilter] = useState<ReviewFilter>("all");
  const [currentId, setCurrentId] = useState<string | null>(null);
  // Decided ids hidden right away, before the refetch lands.
  const [done, setDone] = useState<Set<string>>(new Set());
  const reviewerName = profile?.full_name || user?.email || "";

  const { data, isLoading, isError } = useQuery({ queryKey: ["admin-review-queue"], queryFn: loadQueue });
  const items = (data ?? []).filter((x) => !done.has(x.id));
  const shown = filterQueue(items, filter);
  const current = shown.find((x) => x.id === currentId) ?? shown[0];

  const decide = async (id: string, decision: "approved" | "changes_requested", note: string) => {
    setBusyId(id);
    const { error } = await db.rpc("studio_review_decide", { p_review: id, p_decision: decision, p_note: note });
    setBusyId(null);
    if (error) {
      toast.error(t("saveFailed"));
      return;
    }
    toast.success(t(decision === "approved" ? "approved" : "changesSent"));
    setCurrentId(nextId(shown.map((x) => x.id), id));
    setDone((s) => new Set(s).add(id));
    await qc.invalidateQueries({ queryKey: ["admin-review-queue"] });
  };

  return (
    <DashboardLayout title={t("title")} subtitle={t("subtitle")}>
      <p className="mb-4 text-sm text-muted-foreground">
        {t("capacity", { count: items.length, hours: estimateHours(items.length), rate: REVIEW_HOURS_PER_PREMIUM_CUSTOMER_PER_MONTH })}
      </p>
      {isLoading && <p className="text-sm text-muted-foreground">{t("loading")}</p>}
      {isError && <p role="alert" className="text-sm text-destructive">{t("loadFailed")}</p>}
      <div role="group" aria-label={t("filterLabel")} className="mb-4 flex flex-wrap gap-2">
        {FILTERS.map((f) => (
          <Button
            key={f}
            size="sm"
            variant={filter === f ? "default" : "outline"}
            aria-pressed={filter === f}
            onClick={() => setFilter(f)}
          >
            {t(`filters.${f}`)} ({filterQueue(items, f).length})
          </Button>
        ))}
      </div>
      {!isLoading && !isError && shown.length === 0 && <p className="text-sm text-muted-foreground">{t("empty")}</p>}
      {current && (
        <div className="grid gap-4 lg:grid-cols-[1fr_260px]">
          <div className="space-y-2">
            <p className="text-xs text-muted-foreground">
              {t("position", { n: shown.indexOf(current) + 1, total: shown.length })}
            </p>
            <ReviewCard
              key={current.id}
              item={current}
              reviewerName={reviewerName}
              busy={busyId === current.id}
              onDecide={(d, n) => decide(current.id, d, n)}
            />
          </div>
          <ul aria-label={t("queueLabel")} className="space-y-1">
            {shown.map((x) => {
              const sla = slaLabel(x.created_at);
              return (
                <li key={x.id}>
                  <button
                    type="button"
                    aria-current={x.id === current.id}
                    onClick={() => setCurrentId(x.id)}
                    className={`w-full rounded-md border px-3 py-2 text-start text-sm ${x.id === current.id ? "border-primary bg-accent" : "border-border bg-card hover:bg-accent"}`}
                  >
                    <span className="block truncate font-medium">{x.customer}</span>
                    <span className={`text-xs ${sla.late ? "text-destructive" : "text-muted-foreground"}`}>
                      {t(`kind.${x.kind}`)} · {t(`sla.${sla.key}`, { n: sla.n })}
                    </span>
                  </button>
                </li>
              );
            })}
          </ul>
        </div>
      )}
    </DashboardLayout>
  );
};

export default Review;
