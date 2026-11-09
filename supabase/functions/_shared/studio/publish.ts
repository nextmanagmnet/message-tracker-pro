// Publishing seam. Until the platforms approve our apps, the default is "download": the owner posts it themselves.
// Pure (no Deno or network APIs) so it can be tested.

export type Platform = "instagram" | "facebook" | "tiktok";
export type AccountStatus = "connected" | "needs_reconnect" | "pending_approval" | "revoked";

export interface PublishPost {
  id: string;
  caption: string | null;
  hashtags: string[];
  assetIds: string[];
  platform: Platform;
  scheduledFor?: string | null;
}
export interface PublishAccount {
  id: string;
  platform: Platform;
  externalId: string;
  status: AccountStatus;
}
export type PublishResult = { externalId: string | null; manual: boolean };

export interface Publisher {
  platform: Platform | "download";
  publish(post: PublishPost, account: PublishAccount | null): Promise<PublishResult>;
}

/** Default: nothing is sent anywhere. The caller shows a download and the owner posts it by hand. */
export class DownloadPublisher implements Publisher {
  platform = "download" as const;
  async publish(): Promise<PublishResult> {
    return { externalId: null, manual: true };
  }
}

// TODO: fill from the official Meta docs (Instagram content publishing / Pages) once the Studio Meta app is approved.
export class MetaPublisher implements Publisher {
  platform = "instagram" as const;
  async publish(_post: PublishPost, _account: PublishAccount | null): Promise<PublishResult> {
    throw new Error("MetaPublisher is not configured");
  }
}

// TODO: fill from the official TikTok docs (Content Posting) once the Studio TikTok app is audited.
export class TikTokPublisher implements Publisher {
  platform = "tiktok" as const;
  async publish(_post: PublishPost, _account: PublishAccount | null): Promise<PublishResult> {
    throw new Error("TikTokPublisher is not configured");
  }
}

export type Method = { method: "api" | "download" | "blocked"; reason: string };

/**
 * How a post for this account can go out. `appApproved` = the platform has approved (TikTok: audited) our app for
 * publishing. An unaudited TikTok app can only post privately, which is useless, so it falls back to download too.
 */
export function chooseMethod(account: { status: AccountStatus } | null, appApproved: boolean): Method {
  if (!account) return { method: "download", reason: "no_account" };
  if (account.status === "revoked") return { method: "blocked", reason: "revoked" };
  if (account.status === "needs_reconnect") return { method: "blocked", reason: "needs_reconnect" };
  if (account.status === "pending_approval" || !appApproved) return { method: "download", reason: "app_not_approved" };
  return { method: "api", reason: "ok" };
}

export function publisherFor(m: Method["method"], platform: Platform): Publisher {
  if (m !== "api") return new DownloadPublisher();
  return platform === "tiktok" ? new TikTokPublisher() : new MetaPublisher();
}
