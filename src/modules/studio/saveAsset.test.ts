import { beforeEach, describe, expect, it, vi } from "vitest";

const post = vi.fn();
const put = vi.fn();
vi.mock("@/lib/api", () => ({ api: { post: (...a: unknown[]) => post(...a), put: (...a: unknown[]) => put(...a) } }));

import { addPostFromAsset, assetIdsError, isAssetKind, isValidAssetPath, metaTooBig, postInputError, saveAsset, setPostAssets, type AddPostInput } from "./saveAsset";

const AG = "00000000-0000-0000-0000-00000000000a";
const base: AddPostInput = { agencyId: AG, brandId: "b1", assetId: "a1", format: "image", weekStart: "2026-11-09" };

beforeEach(() => { post.mockReset(); put.mockReset(); });

describe("validators", () => {
  it("path prefix and traversal", () => {
    expect(isValidAssetPath(AG, `${AG}/x.png`)).toBe(true);
    expect(isValidAssetPath(AG, `${AG}/`)).toBe(false);
    expect(isValidAssetPath(AG, `other/x.png`)).toBe(false);
    expect(isValidAssetPath(AG, `${AG}x/x.png`)).toBe(false);
    expect(isValidAssetPath(AG, `${AG}/../b/x.png`)).toBe(false);
    expect(isValidAssetPath("", `/x.png`)).toBe(false);
  });
  it("kind, meta size, lengths, ids", () => {
    expect(isAssetKind("ugc")).toBe(true);
    expect(isAssetKind("story")).toBe(false);
    expect(metaTooBig({ s: "x".repeat(60000) })).toBe(true);
    expect(postInputError(base)).toBeNull();
    expect(postInputError({ ...base, headline: "h".repeat(301) })).toBe("headline");
    expect(postInputError({ ...base, weekStart: "11/09/2026" })).toBe("weekStart");
    expect(assetIdsError(Array.from({ length: 11 }, (_, i) => `a${i}`))).toBe("tooMany");
    expect(assetIdsError(["a", "a"])).toBe("duplicate");
    expect(assetIdsError([])).toBeNull();
  });
});

describe("api helpers", () => {
  it("saveAsset posts the asset and returns its id", async () => {
    post.mockResolvedValue({ id: "new-id" });
    await expect(saveAsset(AG, `${AG}/p.png`, "image", { w: 1 })).resolves.toBe("new-id");
    expect(post).toHaveBeenCalledWith(`studio/${AG}/assets`, { path: `${AG}/p.png`, kind: "image", meta: { w: 1 } });
  });
  it("rejects bad input without calling the server", async () => {
    await expect(saveAsset(AG, "x/p.png", "image")).rejects.toThrow("STUDIO_BAD_REQUEST");
    await expect(setPostAssets(AG, "p", ["a", "a"])).rejects.toThrow("STUDIO_BAD_REQUEST");
    expect(post).not.toHaveBeenCalled();
    expect(put).not.toHaveBeenCalled();
  });
  it("addPostFromAsset defaults empty strings and surfaces errors", async () => {
    post.mockResolvedValueOnce({ id: "p9" });
    await expect(addPostFromAsset(base)).resolves.toBe("p9");
    expect(post.mock.calls[0][1]).toMatchObject({ caption: "", headline: "", cta: "", weekStart: "2026-11-09" });
    post.mockRejectedValueOnce(new Error("forbidden"));
    await expect(addPostFromAsset(base)).rejects.toThrow("forbidden");
  });
  it("setPostAssets sends ids", async () => {
    put.mockResolvedValue({ ok: true });
    await setPostAssets(AG, "p1", ["a1", "a2"]);
    expect(put).toHaveBeenCalledWith(`studio/${AG}/posts/p1/assets`, { assetIds: ["a1", "a2"] });
  });
});
