import { useEffect, useState } from "react";
import { supabase } from "@/integrations/supabase/client";

const TTL = 3600; // seconds
const cache = new Map<string, { url: string; exp: number }>();
const inflight = new Map<string, Promise<string | null>>();

/** Signed URL for a studio-brand path, cached until shortly before it expires. `download` sets the saved file name. */
export function getAssetUrl(path: string, download?: string): Promise<string | null> {
  const key = `${path}|${download ?? ""}`;
  const hit = cache.get(key);
  if (hit && hit.exp > Date.now() + 60_000) return Promise.resolve(hit.url);
  const run = inflight.get(key) ?? (async () => {
    const { data } = await supabase.storage.from("studio-brand").createSignedUrl(path, TTL, download ? { download } : undefined);
    if (data?.signedUrl) cache.set(key, { url: data.signedUrl, exp: Date.now() + TTL * 1000 });
    return data?.signedUrl ?? null;
  })().finally(() => inflight.delete(key));
  inflight.set(key, run);
  return run;
}

/** Lazy: only requests once `enabled` (the card is near the screen, or the viewer is open). */
export function useAssetUrl(path: string | undefined, enabled = true) {
  const [url, setUrl] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);
  useEffect(() => {
    if (!path || !enabled) return;
    let live = true;
    setFailed(false);
    getAssetUrl(path).then((u) => { if (!live) return; setUrl(u); setFailed(!u); }).catch(() => { if (live) setFailed(true); });
    return () => { live = false; };
  }, [path, enabled]);
  return { url, failed };
}
