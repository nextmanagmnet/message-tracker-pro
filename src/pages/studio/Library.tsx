import { useCallback, useEffect, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Skeleton } from "@/components/ui/skeleton";
import { Chip, NotReady } from "@/components/studio/StudioBits";
import { LibraryCard, LibraryViewer } from "@/components/studio/library/LibraryParts";
import { PromoteDialog } from "@/components/studio/promote/PromoteDialog";
import { useStudioBrand } from "@/components/studio/useStudioBrand";
import { db } from "@/hooks/useModules";
import {
  KINDS, PAGE_SIZE, dayBound, emptyFilters, groupCards, mergePages, nextCursor, type Asset, type Filters,
} from "@/modules/studio/library";

const COLS = "id,job_id,kind,storage_path,meta,approved,created_at";

const Library = () => {
  const { t } = useTranslation("studioLibrary");
  const { agencyId, loading: brandLoading, failed: brandFailed, missing, brand } = useStudioBrand();
  const [f, setF] = useState<Filters>(emptyFilters);
  const [assets, setAssets] = useState<Asset[]>([]);
  const [cursor, setCursor] = useState<string | null>(null);
  const [state, setState] = useState<"loading" | "more" | "ready" | "error">("loading");
  const [openKey, setOpenKey] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [promotePost, setPromotePost] = useState<string | null>(null);

  const fetchPage = useCallback(async (filters: Filters, before: string | null) => {
    let q = db.from("studio_assets").select(COLS).eq("agency_id", agencyId);
    if (filters.kind !== "all") q = q.eq("kind", filters.kind);
    if (filters.approved !== "all") q = q.eq("approved", filters.approved === "yes");
    const lo = dayBound(filters.from), hi = dayBound(filters.to, true);
    if (lo) q = q.gte("created_at", lo);
    if (hi) q = q.lt("created_at", hi);
    // lte (not lt) so rows sharing a timestamp (a carousel batch) are not skipped; mergePages dedupes by id.
    // ponytail: breaks only if 24+ rows share one timestamp; switch to a (created_at, id) keyset then.
    if (before) q = q.lte("created_at", before);
    const { data, error } = await q.order("created_at", { ascending: false }).order("id", { ascending: false }).limit(PAGE_SIZE);
    if (error) throw error;
    return (data ?? []) as Asset[];
  }, [agencyId]);

  const ready = !!agencyId && !missing && !brandFailed && !!brand;
  useEffect(() => {
    if (!ready) return;
    let live = true;
    setState("loading"); setAssets([]); setCursor(null);
    fetchPage(f, null)
      .then((p) => { if (!live) return; setAssets(p); setCursor(nextCursor(p)); setState("ready"); })
      .catch(() => { if (live) setState("error"); });
    return () => { live = false; };
  }, [ready, f, fetchPage]);

  const more = async () => {
    setState("more");
    try {
      const p = await fetchPage(f, cursor);
      const merged = mergePages(assets, p);
      // A page of only already-seen rows means timestamp ties swallowed it; stop rather than loop forever.
      setCursor(merged.length === assets.length ? null : nextCursor(p));
      setAssets(merged);
      setState("ready");
    } catch { setState("ready"); toast.error(t("loadMoreFailed")); }
  };

  const cards = useMemo(() => groupCards(assets), [assets]);
  const open = cards.find((c) => c.key === openKey) ?? null;

  const approve = async (ids: string[], value: boolean) => {
    setBusy(true);
    const { error } = await db.from("studio_assets").update({ approved: value }).in("id", ids);
    setBusy(false);
    if (error) { toast.error(t("approveFailed")); return; }
    setAssets((a) => a.map((x) => (ids.includes(x.id) ? { ...x, approved: value } : x)));
    toast.success(t(value ? "approvedToast" : "unapprovedToast"));
  };

  // A promotion is tied to a post, so find the post that uses this picture.
  const promote = async (assetId: string) => {
    setBusy(true);
    const { data, error } = await db.from("studio_posts").select("id").eq("agency_id", agencyId)
      .contains("asset_ids", [assetId]).order("created_at", { ascending: false }).limit(1).maybeSingle();
    setBusy(false);
    if (error) { toast.error(t("promoteFailed")); return; }
    if (!data) { toast.info(t("promoteNoPost")); return; }
    setOpenKey(null);
    setPromotePost(data.id as string);
  };

  const title = t("title");
  if (brandLoading) return <DashboardLayout title={title}><Skeleton className="h-64 w-full" /></DashboardLayout>;
  if (missing || brandFailed || !agencyId) return <DashboardLayout title={title}><NotReady error={brandFailed} /></DashboardLayout>;
  if (!brand) return <DashboardLayout title={title}><div className="max-w-md mx-auto text-center py-16"><p className="text-lg">{t("notSetUp")}</p></div></DashboardLayout>;

  const filtered = f.kind !== "all" || f.approved !== "all" || !!f.from || !!f.to;
  return (
    <DashboardLayout title={title}>
      <div className="space-y-5">
        <div className="space-y-3">
          <div className="flex flex-wrap gap-2" role="group" aria-label={t("filterKind")}>
            <Chip active={f.kind === "all"} onClick={() => setF({ ...f, kind: "all" })}>{t("all")}</Chip>
            {KINDS.map((k) => <Chip key={k} active={f.kind === k} onClick={() => setF({ ...f, kind: k })}>{t(`kinds.${k}`)}</Chip>)}
          </div>
          <div className="flex flex-wrap gap-2" role="group" aria-label={t("filterApproval")}>
            {(["all", "yes", "no"] as const).map((v) => (
              <Chip key={v} active={f.approved === v} onClick={() => setF({ ...f, approved: v })}>{t(`approval.${v}`)}</Chip>
            ))}
          </div>
          <div className="flex flex-wrap items-end gap-3">
            <label className="text-sm space-y-1 block">{t("from")}
              <Input type="date" value={f.from} max={f.to || undefined} onChange={(e) => setF({ ...f, from: e.target.value })} />
            </label>
            <label className="text-sm space-y-1 block">{t("to")}
              <Input type="date" value={f.to} min={f.from || undefined} onChange={(e) => setF({ ...f, to: e.target.value })} />
            </label>
            {filtered && <Button variant="ghost" onClick={() => setF(emptyFilters)}>{t("clear")}</Button>}
          </div>
        </div>

        {state === "loading" ? (
          <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
            {Array.from({ length: 8 }, (_, i) => <Skeleton key={i} className="aspect-square" />)}
          </div>
        ) : state === "error" ? (
          <div className="text-center py-12 space-y-3">
            <p>{t("loadFailed")}</p>
            <Button onClick={() => setF({ ...f })}>{t("retry")}</Button>
          </div>
        ) : cards.length === 0 ? (
          <p className="text-center text-muted-foreground py-16">{t(filtered ? "emptyFiltered" : "empty")}</p>
        ) : (
          <>
            <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
              {cards.map((c) => <LibraryCard key={c.key} card={c} onOpen={() => setOpenKey(c.key)} />)}
            </div>
            {cursor && (
              <div className="text-center">
                <Button size="lg" variant="outline" disabled={state === "more"} onClick={more}>
                  {state === "more" && <Loader2 className="h-4 w-4 animate-spin me-2" />}{t("loadMore")}
                </Button>
              </div>
            )}
          </>
        )}
      </div>
      <LibraryViewer card={open} busy={busy} onClose={() => setOpenKey(null)} onApprove={approve} onPromote={promote} />
      {promotePost && <PromoteDialog postId={promotePost} open onOpenChange={(o) => { if (!o) setPromotePost(null); }} />}
    </DashboardLayout>
  );
};

export default Library;
