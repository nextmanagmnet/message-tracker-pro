import { describe, expect, it } from "vitest";
import {
  buildImageRequest,
  FakeImageProvider,
  getProvider,
  HF_VIDEO_MODELS,
  HiggsfieldImageProvider,
  HiggsfieldVideoProvider,
  NO_TEXT_RULE,
} from "./providers";

const req = { prompt: "a cup of coffee", quality: "fast" as const, aspectRatio: "1:1" as const };

describe("providers", () => {
  it("appends the no-text rule once", () => {
    const r = buildImageRequest(req);
    expect(r.prompt).toContain(NO_TEXT_RULE);
    expect(buildImageRequest(r).prompt).toBe(r.prompt);
  });
  it("fake provider is deterministic and offline", async () => {
    const p = new FakeImageProvider();
    const a = await p.generate(req);
    const b = await p.generate(req);
    expect(a.bytes).toEqual(b.bytes);
    expect(a.contentType).toBe("image/svg+xml");
  });
  it("defaults to fake; higgsfield rejects as not configured without keys", async () => {
    expect(getProvider("image", "best", () => undefined).id).toBe("fake");
    const hf = getProvider("image", "best", (n) => (n.startsWith("STUDIO") ? "higgsfield" : undefined));
    expect(hf.id).toBe("higgsfield");
    await expect(hf.generate(req)).rejects.toThrow(/not configured/);
  });
  it("video provider is env-driven and throws when off", () => {
    expect(() => getProvider("video", "fast", () => undefined)).toThrow(/No video provider/);
    expect(getProvider("video", "fast", (n) => (n === "STUDIO_VIDEO_PROVIDER" ? "higgsfield" : undefined)).id).toBe("higgsfield");
  });
});

const creds = { keyId: "kid", keySecret: "ksecret" };
const json = (o: unknown, status = 200) => new Response(JSON.stringify(o), { status, headers: { "content-type": "application/json" } });
const png = (n = 4, headers: Record<string, string> = {}) =>
  new Response(new Uint8Array(n), { status: 200, headers: { "content-type": "image/png", ...headers } });

// Scripted fetch: returns the queued responses in order and records calls.
function mock(...responses: (Response | Error)[]) {
  const calls: { url: string; init?: RequestInit }[] = [];
  const fn = (async (url: string, init?: RequestInit) => {
    calls.push({ url, init });
    const r = responses.shift();
    if (!r) throw new Error("unexpected fetch");
    if (r instanceof Error) throw r;
    return r;
  }) as unknown as typeof fetch;
  return { fn, calls };
}
const noSleep = async () => {};
const queued = {
  status: "queued",
  request_id: "r1",
  status_url: "https://api.higgsfield.ai/requests/r1/status",
  cancel_url: "https://api.higgsfield.ai/requests/r1/cancel",
};
const done = { status: "completed", images: [{ url: "https://cdn.example.com/a.png" }] };
const img = (m: ReturnType<typeof mock>, extra = {}) => new HiggsfieldImageProvider(creds, { fetchFn: m.fn, sleep: noSleep, ...extra });

describe("HiggsfieldImageProvider", () => {
  it("submits, polls queued -> completed, downloads, sends the key only to Higgsfield", async () => {
    const m = mock(json(queued), json({ status: "queued" }), json({ status: "in_progress" }), json(done), png(8));
    const out = await img(m).generate(req);
    expect(out.bytes?.length).toBe(8);
    expect(out.contentType).toBe("image/png");
    expect(m.calls[0].url).toBe("https://api.higgsfield.ai/z-image/turbo");
    const h = m.calls[0].init?.headers as Record<string, string>;
    expect(h.Authorization).toBe("Key kid:ksecret");
    expect(h["Idempotency-Key"]).toBeTruthy();
    expect(JSON.parse(m.calls[0].init?.body as string)).toMatchObject({ aspect_ratio: "1:1", resolution: "1k" });
    expect(m.calls).toHaveLength(5);
    expect(m.calls[4].init?.headers).toBeUndefined();
  });
  it("best quality uses soul and maps 4:5 to 3:4", async () => {
    const m = mock(json(queued), json(done), png());
    await img(m).generate({ ...req, quality: "best", aspectRatio: "4:5" });
    expect(m.calls[0].url).toContain("higgsfield-ai/soul/v2/standard");
    expect(JSON.parse(m.calls[0].init?.body as string).aspect_ratio).toBe("3:4");
  });
  it("does not send the key to a foreign status_url", async () => {
    const m = mock(json({ ...queued, status_url: "https://evil.example.com/x" }), json(done), png());
    await img(m).generate(req);
    expect(m.calls[1].url).toBe("https://api.higgsfield.ai/requests/r1/status");
  });
  it.each(["failed", "nsfw", "canceled"])("throws on %s", async (status) => {
    const m = mock(json(queued), json({ status, error: "boom" }));
    await expect(img(m).generate(req)).rejects.toThrow(new RegExp(status));
  });
  it("times out while still queued", async () => {
    const m = mock(json(queued), ...Array.from({ length: 50 }, () => json({ status: "queued" })));
    await expect(img(m, { timeoutMs: 1 }).generate(req)).rejects.toThrow(/timed out/);
  });
  it("throws without keys and makes no request", async () => {
    const m = mock();
    await expect(new HiggsfieldImageProvider({ keyId: "x" }, { fetchFn: m.fn }).generate(req)).rejects.toThrow(/not configured/);
    expect(m.calls).toHaveLength(0);
  });
  it("rejects non-https and oversize output, never leaks keys in errors", async () => {
    const bad = mock(json(queued), json({ status: "completed", images: [{ url: "http://cdn.example.com/a.png" }] }));
    await expect(img(bad).generate(req)).rejects.toThrow(/https/);
    const big = mock(json(queued), json(done), png(4, { "content-length": String(999 * 1024 * 1024) }));
    await expect(img(big).generate(req)).rejects.toThrow(/too large/);
    const http = mock(json({ detail: "no" }, 401));
    const err = await img(http)
      .generate(req)
      .catch((e) => String(e));
    expect(err).toContain("HTTP 401");
    expect(err).not.toContain("ksecret");
  });
});

describe("HiggsfieldVideoProvider", () => {
  const vreq = { ...req, prompt: "pan across a cafe", aspectRatio: "9:16" as const };
  const vid = (m: ReturnType<typeof mock>, c = creds) => new HiggsfieldVideoProvider(c, { fetchFn: m.fn, sleep: noSleep });
  const vdone = { status: "completed", video: { url: "https://cdn.example.com/v.mp4" } };
  it("image-to-video (fast) polls and downloads video", async () => {
    const m = mock(json(queued), json(vdone), new Response(new Uint8Array(6), { headers: { "content-type": "video/mp4" } }));
    const out = await vid(m).generate({ ...vreq, referenceImageUrls: ["https://img.example.com/a.jpg"], durationSec: 8 });
    expect(out.contentType).toBe("video/mp4");
    expect(m.calls[0].url).toBe(`https://api.higgsfield.ai/${HF_VIDEO_MODELS.fast.i2v}`);
    expect(JSON.parse(m.calls[0].init?.body as string)).toMatchObject({ image_url: "https://img.example.com/a.jpg", duration: 10 });
  });
  it("text-to-video (best) sends aspect_ratio", async () => {
    const m = mock(json(queued), json(vdone), new Response(new Uint8Array(2)));
    await vid(m).generate({ ...vreq, quality: "best" });
    expect(m.calls[0].url).toBe(`https://api.higgsfield.ai/${HF_VIDEO_MODELS.best.t2v}`);
    expect(JSON.parse(m.calls[0].init?.body as string).aspect_ratio).toBe("9:16");
  });
  it("rejects a non-https reference image and missing keys", async () => {
    await expect(vid(mock()).generate({ ...vreq, referenceImageUrls: ["http://x/a.jpg"] })).rejects.toThrow(/https/);
    await expect(vid(mock(), {}).generate(vreq)).rejects.toThrow(/not configured/);
  });
});
