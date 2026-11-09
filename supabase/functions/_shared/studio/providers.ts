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

// Skeleton only. TODO: the endpoints, auth header, request/response shape and model ids must be filled from
// Higgsfield's docs; nothing here is a guess at their API. Any fetch added here needs a 20 s timeout.
export class HiggsfieldImageProvider implements ImageProvider {
  id = "higgsfield";
  constructor(private apiKey: string | undefined = readEnv("HIGGSFIELD_API_KEY")) {}
  generate(_req: GenRequest): Promise<GenResult> {
    if (!this.apiKey) throw new Error("Higgsfield provider is not configured (HIGGSFIELD_API_KEY is not set)");
    throw new Error("Higgsfield provider is not implemented yet: fill the endpoints from Higgsfield's docs");
  }
}

function readEnv(name: string): string | undefined {
  // deno-lint-ignore no-explicit-any
  return (globalThis as any).Deno?.env?.get(name) || undefined;
}

type Env = (n: string) => string | undefined;

// STUDIO_IMAGE_PROVIDER_FAST / STUDIO_IMAGE_PROVIDER_BEST = "fake" | "higgsfield" (default fake).
export function getProvider(kind: "image", quality: Quality, env?: Env): ImageProvider;
export function getProvider(kind: "video", quality: Quality, env?: Env): VideoProvider;
export function getProvider(kind: "voice", quality: Quality, env?: Env): VoiceProvider;
export function getProvider(kind: Kind, quality: Quality, env: Env = readEnv): ImageProvider | VideoProvider | VoiceProvider {
  const choice = (env(`STUDIO_${kind.toUpperCase()}_PROVIDER_${quality.toUpperCase()}`) ?? "fake").toLowerCase();
  if (kind === "image") {
    if (choice === "higgsfield") return new HiggsfieldImageProvider(env("HIGGSFIELD_API_KEY"));
    return new FakeImageProvider();
  }
  throw new Error(`No ${kind} provider available yet`);
}
