import { useMemo, useState, type ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Check, Download, ImageIcon, Loader2, Megaphone, Pencil, RotateCcw, SkipForward, Sparkles } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { cn } from "@/lib/utils";
import { PostPreview, type PostSpec } from "@/modules/studio/renderer";
import { isHex } from "@/modules/studio/setup";
import { parseCreateError } from "@/modules/studio/create";
import {
  allowedMoves, canEdit, captionForPaste, isReadyToPost, parseHashtags, statusMeta, type PostStatus, type StudioPost,
} from "@/modules/studio/week";
import { PromoteDialog } from "../promote/PromoteDialog";
import type { StudioBrand } from "../useStudioBrand";
import { downloadPostImage, useSignedPath, usePostActions, usePostImage } from "./usePosts";

export function buildSpec(post: StudioPost, brand: StudioBrand, logoUrl?: string | null, imageUrl?: string | null): PostSpec {
  const colors = (Array.isArray(brand.colors) ? (brand.colors as unknown[]) : []).filter((c): c is string => typeof c === "string" && isHex(c));
  const spec: PostSpec = {
    canvas: post.format === "story" ? "story" : "square",
    headline: post.headline?.trim() || post.title?.trim() || brand.name,
    cta: post.cta?.trim() || undefined,
    background: colors.length > 1 ? [colors[0], colors[1]] : colors[0] ?? "#1f2937",
    colors: { text: "#ffffff", accent: colors[2] ?? colors[1] ?? "#f59e0b" },
    direction: "auto",
  };
  if (imageUrl) { spec.backgroundImage = imageUrl; spec.overlay = 0.35; }
  if (logoUrl) spec.logo = { url: logoUrl, position: "top-right" };
  return spec;
}

const REGEN_ERR = { no_credits: "regenNoCredits", daily_cap: "regenDailyCap", forbidden: "regenForbidden", other: "regenFailed" } as const;

export const StatusBadge = ({ status }: { status: PostStatus }) => {
  const { t } = useTranslation("studioWeek");
  return <span className={cn("inline-block rounded-full px-3 py-1 text-sm font-medium", statusMeta(status).badge)}>{t(`status.${status}`)}</span>;
};

/** One post: live preview, text, and the Approve / Change / Skip buttons. `children` = extra controls (calendar scheduling). */
export const PostCard = ({ post, brand, children }: { post: StudioPost; brand: StudioBrand; children?: ReactNode }) => {
  const { t } = useTranslation("studioWeek");
  const { setStatus, update, regenPicture } = usePostActions();
  const logo = useSignedPath(brand.logo_path);
  const image = usePostImage(post.agency_id, post.asset_ids?.[0]);
  const spec = useMemo(() => buildSpec(post, brand, logo.data, image.data), [post, brand, logo.data, image.data]);

  const [editing, setEditing] = useState(false);
  const [headline, setHeadline] = useState("");
  const [caption, setCaption] = useState("");
  const [cta, setCta] = useState("");
  const [tags, setTags] = useState("");
  const [promote, setPromote] = useState(false);
  const [saving, setSaving] = useState(false);

  const moves = allowedMoves(post.status);
  const busy = setStatus.isPending || update.isPending || regenPicture.isPending;

  const move = (status: PostStatus) =>
    setStatus.mutate({ agencyId: post.agency_id, id: post.id, status }, { onError: () => toast.error(t("actionFailed")) });
  const open = () => {
    setHeadline(post.headline ?? ""); setCaption(post.caption ?? ""); setCta(post.cta ?? "");
    setTags((post.hashtags ?? []).join(" ")); setEditing(true);
  };
  const save = () =>
    update.mutate(
      { agencyId: post.agency_id, id: post.id, patch: { headline: headline.trim(), caption: caption.trim(), cta: cta.trim(), hashtags: parseHashtags(tags) } },
      { onSuccess: () => { toast.success(t("saved")); setEditing(false); }, onError: () => toast.error(t("saveFailed")) },
    );

  const regen = (quality: "fast" | "best") =>
    regenPicture.mutate({ post, quality }, {
      onSuccess: () => toast.success(t("regenDone")),
      onError: (e) => toast.error(t(REGEN_ERR[parseCreateError(e)])),
    });

  // Manual posting path: copy first (needs the click's user activation), then start the download.
  const downloadAndCopy = async () => {
    setSaving(true);
    let copied = false;
    try { await navigator.clipboard.writeText(captionForPaste(post)); copied = true; } catch { /* shown below */ }
    try {
      const had = await downloadPostImage(post.agency_id, post.asset_ids?.[0]);
      if (!had) toast.info(t("noPicture"));
      toast[copied ? "success" : "error"](t(copied ? "copied" : "copyFailed"));
    } catch { toast.error(t("downloadFailed")); } finally { setSaving(false); }
  };

  return (
    <article className="rounded-2xl border bg-card p-4 space-y-4">
      <div className="flex justify-center rounded-xl bg-muted overflow-hidden">
        <PostPreview spec={spec} className="max-h-[420px] w-auto" />
      </div>
      <div className="flex items-center justify-between gap-2"><StatusBadge status={post.status} /></div>

      {editing ? (
        <div className="space-y-3">
          <label className="block space-y-1"><span className="text-sm font-medium">{t("headline")}</span>
            <Input className="h-12 text-base" value={headline} onChange={(e) => setHeadline(e.target.value)} /></label>
          <label className="block space-y-1"><span className="text-sm font-medium">{t("caption")}</span>
            <Textarea className="text-base min-h-32" value={caption} onChange={(e) => setCaption(e.target.value)} /></label>
          <label className="block space-y-1"><span className="text-sm font-medium">{t("cta")}</span>
            <Input className="h-12 text-base" value={cta} onChange={(e) => setCta(e.target.value)} /></label>
          <label className="block space-y-1"><span className="text-sm font-medium">{t("hashtags")}</span>
            <Input className="h-12 text-base" value={tags} onChange={(e) => setTags(e.target.value)} /></label>
          <div className="grid gap-2 sm:grid-cols-2">
            <Button type="button" variant="outline" size="lg" disabled={busy || !post.prompt} onClick={() => regen("fast")}>
              {regenPicture.isPending ? <Loader2 className="w-5 h-5 me-2 animate-spin" /> : <ImageIcon className="w-5 h-5 me-2" />}
              {regenPicture.isPending ? t("regenWorking") : t("regenPicture")}
            </Button>
            <Button type="button" variant="ghost" size="lg" disabled={busy || !post.prompt} onClick={() => regen("best")}>
              <Sparkles className="w-5 h-5 me-2" />{t("regenBest")}
            </Button>
          </div>
          {!post.prompt && <p className="text-sm text-muted-foreground">{t("regenNoPrompt")}</p>}
          <div className="flex gap-3">
            <Button size="lg" className="h-14 flex-1 text-lg" onClick={save} disabled={busy}>
              {update.isPending && <Loader2 className="w-5 h-5 me-2 animate-spin" />}{t("save")}
            </Button>
            <Button size="lg" variant="outline" className="h-14 text-lg" onClick={() => setEditing(false)}>{t("cancel")}</Button>
          </div>
        </div>
      ) : (
        <div className="space-y-2">
          {post.headline && <h3 className="text-xl font-semibold">{post.headline}</h3>}
          <p className="text-base leading-relaxed whitespace-pre-line">{post.caption}</p>
          {!!post.hashtags?.length && <p dir="auto" className="text-sm text-muted-foreground">{post.hashtags.join(" ")}</p>}
        </div>
      )}

      {!editing && (
        <div className="grid gap-3 sm:grid-cols-3">
          {moves.includes("approved") && (
            <Button size="lg" className="h-14 text-lg bg-emerald-600 hover:bg-emerald-700 text-white" disabled={busy} onClick={() => move("approved")}>
              <Check className="w-5 h-5 me-2" />{t("approve")}
            </Button>
          )}
          {canEdit(post.status) && (
            <Button size="lg" variant="outline" className="h-14 text-lg" disabled={busy} onClick={open}>
              <Pencil className="w-5 h-5 me-2" />{t("change")}
            </Button>
          )}
          {moves.includes("skipped") && (
            <Button size="lg" variant="outline" className="h-14 text-lg" disabled={busy} onClick={() => move("skipped")}>
              <SkipForward className="w-5 h-5 me-2 rtl:rotate-180" />{t("skip")}
            </Button>
          )}
          {moves.includes("draft") && (
            <Button size="lg" variant="ghost" className="h-14 text-lg" disabled={busy} onClick={() => move("draft")}>
              <RotateCcw className="w-5 h-5 me-2" />{t(post.status === "skipped" ? "bringBack" : "undo")}
            </Button>
          )}
        </div>
      )}
      {!editing && isReadyToPost(post.status) && (
        <div className="grid gap-3 sm:grid-cols-2">
          <Button size="lg" variant="outline" className="h-14 text-lg" disabled={saving} onClick={downloadAndCopy}>
            {saving ? <Loader2 className="w-5 h-5 me-2 animate-spin" /> : <Download className="w-5 h-5 me-2" />}{t("downloadCopy")}
          </Button>
          <Button size="lg" variant="outline" className="h-14 text-lg" onClick={() => setPromote(true)}>
            <Megaphone className="w-5 h-5 me-2" />{t("promote")}
          </Button>
        </div>
      )}
      {promote && <PromoteDialog postId={post.id} open={promote} onOpenChange={setPromote} />}
      {children}
    </article>
  );
};
