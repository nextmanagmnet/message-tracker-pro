import { describe, expect, it } from "vitest";
import { canAfford, checkUpload, costFor, inlineImage, parseCreateError, validateRequest } from "./create";

describe("validateRequest", () => {
  it("checks length and availability", () => {
    expect(validateRequest("  ", "image")).toBe("too_short");
    expect(validateRequest("TEST post", "image")).toBeNull();
    expect(validateRequest("x".repeat(2001), "carousel")).toBe("too_long");
    expect(validateRequest("TEST post", "video")).toBe("coming_soon");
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
    expect(parseCreateError(new Error("boom"))).toBe("other");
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
