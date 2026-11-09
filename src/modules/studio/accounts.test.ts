import { describe, expect, it } from "vitest";
import { ACCOUNT_COLUMNS, connectOutcome, visibleAccounts, type SocialAccount } from "./accounts";

const acc = (status: SocialAccount["status"]): SocialAccount => ({
  id: status, platform: "instagram", external_id: "x", display_name: null, avatar_url: null,
  status, connected_at: "2026-01-01", last_checked_at: null,
});

describe("accounts", () => {
  it("never asks for the token column", () => expect(ACCOUNT_COLUMNS).not.toContain("token"));
  it("hides revoked accounts", () =>
    expect(visibleAccounts([acc("connected"), acc("revoked"), acc("needs_reconnect")]).map((a) => a.id)).toEqual([
      "connected", "needs_reconnect",
    ]));
  it("treats not configured or a missing url as waiting", () => {
    expect(connectOutcome({ configured: false })).toBe("waiting");
    expect(connectOutcome({})).toBe("waiting");
    expect(connectOutcome({ url: "https://example.test" })).toBe("redirect");
  });
});
