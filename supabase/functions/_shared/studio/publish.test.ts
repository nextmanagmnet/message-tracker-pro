import { describe, expect, it } from "vitest";
import { chooseMethod, DownloadPublisher, MetaPublisher, publisherFor, TikTokPublisher } from "./publish";

describe("chooseMethod", () => {
  it("downloads without an account", () => expect(chooseMethod(null, true).method).toBe("download"));
  it("downloads until the app is approved (unaudited tiktok is private-only)", () => {
    expect(chooseMethod({ status: "connected" }, false)).toEqual({ method: "download", reason: "app_not_approved" });
    expect(chooseMethod({ status: "pending_approval" }, true).method).toBe("download");
  });
  it("blocks revoked / stale accounts", () => {
    expect(chooseMethod({ status: "revoked" }, true).method).toBe("blocked");
    expect(chooseMethod({ status: "needs_reconnect" }, true).reason).toBe("needs_reconnect");
  });
  it("uses the api when connected and approved", () => expect(chooseMethod({ status: "connected" }, true).method).toBe("api"));
});

describe("publishers", () => {
  it("download is manual", async () => expect(await new DownloadPublisher().publish()).toEqual({ externalId: null, manual: true }));
  it("api publishers are not configured", async () => {
    const p = { id: "t", caption: null, hashtags: [], assetIds: [], platform: "instagram" as const };
    await expect(new MetaPublisher().publish(p, null)).rejects.toThrow("not configured");
    await expect(new TikTokPublisher().publish(p, null)).rejects.toThrow("not configured");
  });
  it("picks by method", () => {
    expect(publisherFor("download", "tiktok")).toBeInstanceOf(DownloadPublisher);
    expect(publisherFor("api", "tiktok")).toBeInstanceOf(TikTokPublisher);
  });
});
