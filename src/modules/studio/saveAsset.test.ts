import { beforeEach, describe, expect, it, vi } from "vitest";

const rpc = vi.fn();
vi.mock("@/hooks/useModules", () => ({ db: { rpc: (...a: unknown[]) => rpc(...a) } }));

import { addPostFromAsset, assetIdsError, isAssetKind, isValidAssetPath, metaTooBig, postInputError, saveAsset, setPostAssets, type AddPostInput } from "./saveAsset";

const AG = "00000000-0000-0000-0000-00000000000a";
const base: AddPostInput = { agencyId: AG, brandId: "b1", assetId: "a1", format: "image", weekStart: "2026-11-09" };

beforeEach(() => rpc.mockReset());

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

describe("rpc helpers", () => {
  it("saveAsset calls the RPC with mapped args", async () => {
    rpc.mockResolvedValue({ data: "new-id", error: null });
    await expect(saveAsset(AG, `${AG}/p.png`, "image", { w: 1 })).resolves.toBe("new-id");
    expect(rpc).toHaveBeenCalledWith("studio_save_asset", { p_agency: AG, p_storage_path: `${AG}/p.png`, p_kind: "image", p_meta: { w: 1 } });
  });
  it("rejects bad input without calling the server", async () => {
    await expect(saveAsset(AG, "x/p.png", "image")).rejects.toThrow("STUDIO_BAD_REQUEST");
    await expect(setPostAssets("p", ["a", "a"])).rejects.toThrow("STUDIO_BAD_REQUEST");
    expect(rpc).not.toHaveBeenCalled();
  });
  it("addPostFromAsset defaults empty strings and surfaces errors", async () => {
    rpc.mockResolvedValue({ data: null, error: { message: "STUDIO_FORBIDDEN" } });
    await expect(addPostFromAsset(base)).rejects.toThrow("STUDIO_FORBIDDEN");
    expect(rpc.mock.calls[0][1]).toMatchObject({ p_caption: "", p_headline: "", p_cta: "", p_week_start: "2026-11-09" });
  });
  it("setPostAssets sends ids", async () => {
    rpc.mockResolvedValue({ data: null, error: null });
    await setPostAssets("p1", ["a1", "a2"]);
    expect(rpc).toHaveBeenCalledWith("studio_set_post_assets", { p_post: "p1", p_asset_ids: ["a1", "a2"] });
  });
});
