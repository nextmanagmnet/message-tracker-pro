import { describe, expect, it } from "vitest";
import { buildImageRequest, FakeImageProvider, getProvider, NO_TEXT_RULE } from "./providers";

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
  it("defaults to fake; higgsfield throws not configured without a key", () => {
    expect(getProvider("image", "best", () => undefined).id).toBe("fake");
    const hf = getProvider("image", "best", (n) => (n.startsWith("STUDIO") ? "higgsfield" : undefined));
    expect(hf.id).toBe("higgsfield");
    expect(() => hf.generate(req)).toThrow(/not configured/);
  });
});
