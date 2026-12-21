// One swappable interface for image/video/voice generators. Owners only ever see quality (fast|best), never model names.
// Our own renderer draws all Arabic text and logos, so image prompts always forbid text.
export type Quality = "fast" | "best";
export type AspectRatio = "1:1" | "4:5" | "9:16" | "16:9";
export type Kind = "image" | "video" | "voice";

export interface GenRequest {
  prompt: string;
  quality: Quality;
  aspectRatio: AspectRatio;
  referenceImageUrls?: string[];
}
export interface GenResult {
  bytes?: Uint8Array;
  url?: string;
  contentType: string;
  cost: number; // provider units; the provider decides what a unit is, the caller only records it
}
export interface ImageProvider {
  id: string;
  generate(req: GenRequest): Promise<GenResult>;
}
export interface VideoProvider {
  id: string;
  generate(req: GenRequest & { durationSec?: number }): Promise<GenResult>;
}
export interface VoiceProvider {
  id: string;
  generate(req: { text: string; quality: Quality; voice?: string }): Promise<GenResult>;
}

export const NO_TEXT_RULE = "No text, no letters, no words, no numbers, no logos, no watermarks anywhere in the image.";

// Shared request builder: every image prompt gets the no-text rule (idempotent).
export function buildImageRequest(req: GenRequest): GenRequest {
  const prompt = req.prompt.trim();
  return prompt.includes(NO_TEXT_RULE) ? { ...req, prompt } : { ...req, prompt: `${prompt}\n\n${NO_TEXT_RULE}` };
}

const SIZES: Record<AspectRatio, [number, number]> = {
  "1:1": [1024, 1024],
  "4:5": [1024, 1280],
  "9:16": [1080, 1920],
  "16:9": [1920, 1080],
};

function hash(s: string): number {
  let h = 2166136261;
  for (let i = 0; i < s.length; i++) h = Math.imul(h ^ s.charCodeAt(i), 16777619);
  return h >>> 0;
}

// No network, deterministic placeholder (SVG, no text) so everything works without keys.
export class FakeImageProvider implements ImageProvider {
  id = "fake";
  async generate(req: GenRequest): Promise<GenResult> {
    const h = hash(`${req.prompt}|${req.quality}|${req.aspectRatio}`);
    const [w, ht] = SIZES[req.aspectRatio];
    const c1 = `hsl(${h % 360} 60% 55%)`;
    const c2 = `hsl(${(h >>> 9) % 360} 60% 35%)`;
    const svg =
      `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${ht}" viewBox="0 0 ${w} ${ht}">` +
      `<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="${c1}"/>` +
      `<stop offset="1" stop-color="${c2}"/></linearGradient></defs><rect width="100%" height="100%" fill="url(#g)"/></svg>`;
    return { bytes: new TextEncoder().encode(svg), contentType: "image/svg+xml", cost: 0 };
  }
}

// ---- Higgsfield (built from https://docs.higgsfield.ai, checked 2026-11-10) ----
// Confirmed: POST https://api.higgsfield.ai/{model-path}, header `Authorization: Key {ID}:{SECRET}`, `Idempotency-Key`,
// response {status, request_id, status_url, cancel_url}; statuses queued|in_progress|completed|failed|nsfw|canceled;
// outputs at images[].url / video.url; poll 2 s growing to 10 s; outputs expire (expires_at), so we download and store.
const HF_BASE = "https://api.higgsfield.ai";
// Model paths per quality. Image bodies differ per model, see imageBody().
export const HF_IMAGE_MODELS: Record<Quality, string> = {
  fast: "z-image/turbo", // docs/models/z-image-turbo/generate.md
  best: "higgsfield-ai/soul/v2/standard", // docs/models/soul-2/generate.md
};
// Video: Hailuo 2.3 Standard (fast) and Kling 3.0 Pro (best), text-to-video and image-to-video paths all from the docs.
export const HF_VIDEO_MODELS: Record<Quality, { t2v: string; i2v: string }> = {
  fast: { t2v: "minimax/hailuo-2.3/standard/text-to-video", i2v: "minimax/hailuo-2.3/standard/image-to-video" },
  best: { t2v: "kling-video/v3.0/pro/text-to-video", i2v: "kling-video/v3.0/pro/image-to-video" },
};
// TODO(docs/concepts/billing-and-retention.md, docs/enterprise/usage-and-billing.md): no per-request cost field is
// documented in the status response, so cost is recorded as 0 until a price source is confirmed.
export const HF_COST_UNKNOWN = 0;
export const HF_MAX_IMAGE_BYTES = 25 * 1024 * 1024;
export const HF_MAX_VIDEO_BYTES = 250 * 1024 * 1024;
const POLL_START_MS = 2000;
const POLL_MAX_MS = 10000;
const HTTP_TIMEOUT_MS = 20000; // per request, not the overall deadline

export interface HfCreds {
  keyId?: string;
  keySecret?: string;
}
export interface HfOptions {
  fetchFn?: typeof fetch;
  sleep?: (ms: number) => Promise<void>;
  timeoutMs?: number; // overall deadline for submit + polling
}

const isHttps = (u: unknown): u is string => {
  try {
    return typeof u === "string" && new URL(u).protocol === "https:";
  } catch {
    return false;
  }
};

async function hfFetch(f: typeof fetch, url: string, init: RequestInit, what: string): Promise<Response> {
  // Never put the URL or headers in messages: they can carry secrets.
  try {
    return await f(url, { ...init, signal: AbortSignal.timeout(HTTP_TIMEOUT_MS) });
  } catch {
    throw new Error(`Higgsfield ${what} request failed (network or timeout)`);
  }
}

async function readCapped(res: Response, max: number): Promise<Uint8Array> {
  const len = Number(res.headers.get("content-length") ?? 0);
  if (len > max) throw new Error("Higgsfield output is too large");
  const reader = res.body?.getReader();
  if (!reader) {
    const b = new Uint8Array(await res.arrayBuffer());
    if (b.length > max) throw new Error("Higgsfield output is too large");
    return b;
  }
  const chunks: Uint8Array[] = [];
  let total = 0;
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    total += value.length;
    if (total > max) {
      await reader.cancel();
      throw new Error("Higgsfield output is too large");
    }
    chunks.push(value);
  }
  const out = new Uint8Array(total);
  let o = 0;
  for (const c of chunks) {
    out.set(c, o);
    o += c.length;
  }
  return out;
}

// deno-lint-ignore no-explicit-any
type Json = Record<string, any>;

// Submit, poll, download the first output. `pick` extracts the output URL from a completed status body.
async function runHiggsfield(
  path: string,
  body: Record<string, unknown>,
  creds: HfCreds,
  pick: (s: Json) => unknown,
  maxBytes: number,
  defaultType: string,
  opts: HfOptions,
): Promise<{ bytes: Uint8Array; contentType: string; requestId: string }> {
  if (!creds.keyId || !creds.keySecret) {
    throw new Error("Higgsfield provider is not configured (HIGGSFIELD_KEY_ID and HIGGSFIELD_KEY_SECRET are not set)");
  }
  const f = opts.fetchFn ?? fetch;
  const sleep = opts.sleep ?? ((ms: number) => new Promise<void>((r) => setTimeout(r, ms)));
  const deadline = Date.now() + (opts.timeoutMs ?? 180000);
  const headers = {
    Authorization: `Key ${creds.keyId}:${creds.keySecret}`,
    "Content-Type": "application/json",
    Accept: "application/json",
  };

  const sub = await hfFetch(
    f,
    `${HF_BASE}/${path}`,
    { method: "POST", headers: { ...headers, "Idempotency-Key": crypto.randomUUID() }, body: JSON.stringify(body) },
    "submit",
  );
  if (!sub.ok) throw new Error(`Higgsfield submit failed (HTTP ${sub.status})`);
  const job: Json = await sub.json();
  const requestId = String(job?.request_id ?? "");
  if (!requestId) throw new Error("Higgsfield submit returned no request_id");
  // Our key is sent to this URL, so only trust it on Higgsfield's own host; else build it from the id.
  const given = isHttps(job.status_url) ? new URL(job.status_url) : null;
  const statusUrl =
    given && given.hostname === "api.higgsfield.ai" ? given.toString() : `${HF_BASE}/requests/${encodeURIComponent(requestId)}/status`;

  let wait = POLL_START_MS;
  for (;;) {
    const r = await hfFetch(f, statusUrl, { headers }, "status");
    if (!r.ok) throw new Error(`Higgsfield status check failed (HTTP ${r.status})`);
    const s: Json = await r.json();
    if (s.status === "completed") {
      const url = pick(s);
      // SSRF: only download from https URLs returned by Higgsfield, with no credentials attached.
      if (!isHttps(url)) throw new Error("Higgsfield completed without a valid https output URL");
      const dl = await hfFetch(f, url, {}, "download");
      if (!dl.ok) throw new Error(`Higgsfield download failed (HTTP ${dl.status})`);
      const bytes = await readCapped(dl, maxBytes);
      return { bytes, contentType: dl.headers.get("content-type")?.split(";")[0] || defaultType, requestId };
    }
    if (s.status === "failed" || s.status === "nsfw" || s.status === "canceled") {
      const why = s.status === "failed" && typeof s.error === "string" ? `: ${s.error.slice(0, 200)}` : "";
      throw new Error(`Higgsfield request ${s.status}${why}`);
    }
    // queued | in_progress (unknown statuses keep polling until the deadline)
    if (Date.now() + wait > deadline) throw new Error("Higgsfield request timed out");
    await sleep(wait + Math.floor(Math.random() * 250));
    wait = Math.min(Math.round(wait * 1.5), POLL_MAX_MS);
  }
}

// Our 4:5 is not offered by either image model; 3:4 is the nearest (the renderer crops).
const nearest = (a: AspectRatio) => (a === "4:5" ? "3:4" : a);

function imageBody(quality: Quality, req: GenRequest): Record<string, unknown> {
  const aspect_ratio = nearest(req.aspectRatio);
  // TODO(docs/models/marketing-studio-image.md): referenceImageUrls are not sent; z-image/turbo has no reference
  // field and soul needs a character reference id.
  if (quality === "fast") return { prompt: req.prompt.slice(0, 800), aspect_ratio, resolution: "1k" };
  return { prompt: req.prompt, aspect_ratio, resolution: "1080p", batch_size: 1 };
}

const envCreds = (): HfCreds => ({ keyId: readEnv("HIGGSFIELD_KEY_ID"), keySecret: readEnv("HIGGSFIELD_KEY_SECRET") });

export class HiggsfieldImageProvider implements ImageProvider {
  id = "higgsfield";
  constructor(
    private creds: HfCreds = envCreds(),
    private opts: HfOptions = {},
  ) {}
  async generate(req: GenRequest): Promise<GenResult> {
    const r = await runHiggsfield(
      HF_IMAGE_MODELS[req.quality],
      imageBody(req.quality, req),
      this.creds,
      (s) => s.images?.[0]?.url,
      HF_MAX_IMAGE_BYTES,
      "image/png",
      this.opts,
    );
    return { bytes: r.bytes, contentType: r.contentType, cost: HF_COST_UNKNOWN };
  }
}

export class HiggsfieldVideoProvider implements VideoProvider {
  id = "higgsfield";
  constructor(
    private creds: HfCreds = envCreds(),
    private opts: HfOptions = {},
  ) {}
  // Image-to-video when referenceImageUrls[0] is set (must be a public https URL), else text-to-video.
  async generate(req: GenRequest & { durationSec?: number }): Promise<GenResult> {
    const image = req.referenceImageUrls?.[0];
    if (image && !isHttps(image)) throw new Error("Higgsfield image-to-video needs a public https image URL");
    const models = HF_VIDEO_MODELS[req.quality];
    const body: Record<string, unknown> = { prompt: req.prompt };
    if (image) body.image_url = image;
    if (req.durationSec) {
      // hailuo accepts only 6 or 10; kling 3..15.
      body.duration = req.quality === "fast" ? (req.durationSec > 6 ? 10 : 6) : Math.min(15, Math.max(3, Math.round(req.durationSec)));
    }
    // Kling text-to-video takes aspect_ratio (16:9, 9:16, 1:1); image-to-video and hailuo have none.
    if (!image && req.quality === "best") body.aspect_ratio = ["16:9", "9:16", "1:1"].includes(req.aspectRatio) ? req.aspectRatio : "9:16";
    const r = await runHiggsfield(
      image ? models.i2v : models.t2v,
      body,
      this.creds,
      (s) => s.video?.url,
      HF_MAX_VIDEO_BYTES,
      "video/mp4",
      { timeoutMs: 600000, ...this.opts },
    );
    return { bytes: r.bytes, contentType: r.contentType, cost: HF_COST_UNKNOWN };
  }
}

function readEnv(name: string): string | undefined {
  // deno-lint-ignore no-explicit-any
  return (globalThis as any).Deno?.env?.get(name) || undefined;
}

type Env = (n: string) => string | undefined;

// STUDIO_IMAGE_PROVIDER_FAST / _BEST and STUDIO_VIDEO_PROVIDER = "fake" | "higgsfield" (default fake; there is no fake video).
export function getProvider(kind: "image", quality: Quality, env?: Env): ImageProvider;
export function getProvider(kind: "video", quality: Quality, env?: Env): VideoProvider;
export function getProvider(kind: "voice", quality: Quality, env?: Env): VoiceProvider;
export function getProvider(kind: Kind, quality: Quality, env: Env = readEnv): ImageProvider | VideoProvider | VoiceProvider {
  const creds = { keyId: env("HIGGSFIELD_KEY_ID"), keySecret: env("HIGGSFIELD_KEY_SECRET") };
  if (kind === "image") {
    const choice = (env(`STUDIO_IMAGE_PROVIDER_${quality.toUpperCase()}`) ?? "fake").toLowerCase();
    if (choice === "higgsfield") return new HiggsfieldImageProvider(creds);
    return new FakeImageProvider();
  }
  if (kind === "video" && (env("STUDIO_VIDEO_PROVIDER") ?? "").toLowerCase() === "higgsfield") return new HiggsfieldVideoProvider(creds);
  throw new Error(`No ${kind} provider available yet`);
}
