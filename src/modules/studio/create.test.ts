import { describe, expect, it } from "vitest";
import { canAfford, checkUpload, clampSec, costFor, defaultDialect, inlineImage, parseCreateError, validateRequest } from "./create";

describe("validateRequest", () => {
  it("checks length and availability", () => {
    expect(validateRequest("  ", "image")).toBe("too_short");
    expect(validateRequest("TEST post", "image")).toBeNull();
    expect(validateRequest("x".repeat(2001), "carousel")).toBe("too_long");
    expect(validateRequest("TEST post", "video")).toBeNull();
    expect(validateRequest("TEST", "video")).toBe("too_short");
    expect(validateRequest("TEST short", "ugc")).toBeNull();
    expect(validateRequest("TEST shor", "ugc")).toBe("too_short");
  });
});

describe("clampSec / defaultDialect", () => {
  it("keeps durations inside each function's range", () => {
    expect(clampSec("video", 2)).toBe(6);
    expect(clampSec("video", 90)).toBe(60);
    expect(clampSec("video", 20.4)).toBe(20);
    expect(clampSec("ugc", 10)).toBe(15);
    expect(clampSec("ugc", 60)).toBe(45);
    expect(clampSec("ugc", NaN)).toBe(30);
  });
  it("picks a dialect from the UI language", () => {
    expect(defaultDialect("ar-SA")).toBe("gulf");
    expect(defaultDialect("en")).toBe("english");
    expect(defaultDialect(undefined)).toBe("english");
  });
});

describe("checkUpload", () => {
  it("enforces count, type and size", () => {
    expect(checkUpload({ type: "image/png", size: 100 }, 5)).toBe("max");
    expect(checkUpload({ type: "application/pdf", size: 100 }, 0)).toBe("type");
    expect(checkUpload({ type: "image/png", size: 9 * 1024 * 1024 }, 0)).toBe("size");
    expect(checkUpload({ type: "image/jpeg", size: 100 }, 4)).toBeNull();
  });
});

describe("parseCreateError", () => {
  it("recognises credit and cap errors", () => {
    expect(parseCreateError(Object.assign(new Error("Not enough credits"), { code: "no_credits" }))).toBe("no_credits");
    expect(parseCreateError(new Error("STUDIO_NO_CREDITS"))).toBe("no_credits");
    expect(parseCreateError(new Error("STUDIO_DAILY_CAP"))).toBe("daily_cap");
    expect(parseCreateError(Object.assign(new Error("x"), { code: "daily_cap" }))).toBe("daily_cap");
    expect(parseCreateError(Object.assign(new Error("No permission"), { code: "no_permission" }))).toBe("forbidden");
    expect(parseCreateError(Object.assign(new Error("No consent"), { code: "CONSENT_REVOKED" }))).toBe("forbidden");
    expect(parseCreateError(new Error("STUDIO_FORBIDDEN"))).toBe("forbidden");
    expect(parseCreateError(new Error("boom"))).toBe("other");
    expect(parseCreateError(null)).toBe("other");
  });
});

describe("cost helpers", () => {
  const rows = [{ kind: "image", quality: "fast", credits: 2 }];
  it("finds cost and affordability", () => {
    expect(costFor(rows, "image", "fast")).toBe(2);
    expect(costFor(rows, "image", "best")).toBeNull();
    expect(canAfford(1, 2)).toBe(false);
    expect(canAfford(null, 2)).toBe(true);
  });
});

describe("inlineImage", () => {
  const ok = (type: string) => async () => ({
    ok: true,
    headers: { get: () => type },
    arrayBuffer: async () => new Uint8Array([1, 2, 3]).buffer,
  });
  it("builds a data URI", async () => {
    expect(await inlineImage("https://x.test/a.png", ok("image/png"))).toBe("data:image/png;base64,AQID");
  });
  it("passes data URIs through and fails softly", async () => {
    expect(await inlineImage("data:image/png;base64,AA==", ok("image/png"))).toBe("data:image/png;base64,AA==");
    expect(await inlineImage("https://x.test/a", ok("text/html"))).toBeUndefined();
    expect(
      await inlineImage("https://x.test/a", async () => {
        throw new Error("net");
      }),
    ).toBeUndefined();
    expect(await inlineImage(undefined, ok("image/png"))).toBeUndefined();
  });
});

import { clampCount, summarizeBatch } from "./create";

describe("clampCount and summarizeBatch", () => {
  it("keeps the picture count between 1 and 4", () => {
    expect([clampCount(0), clampCount(2.4), clampCount(9), clampCount(NaN)]).toEqual([1, 2, 4, 1]);
  });
  it("separates successes from failures", async () => {
    const r = await Promise.allSettled([Promise.resolve(1), Promise.reject(new Error("STUDIO_NO_CREDITS")), Promise.resolve(3)]);
    const s = summarizeBatch(r);
    expect(s.ok).toEqual([1, 3]);
    expect(s.failed).toBe(1);
    expect(parseCreateError(s.firstError)).toBe("no_credits");
  });
});
