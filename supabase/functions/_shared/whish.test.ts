import { afterEach, describe, expect, it, vi } from "vitest";
import { readEnvelope, settleWhish, whishAmount, whishConfig, WHISH_SANDBOX } from "./whish";

describe("whishAmount", () => {
  it("formats USD and LBP the way Whish wants", () => {
    expect(whishAmount(1, "USD")).toEqual({ value: "1.00" });
    expect(whishAmount(12.5, "USD")).toEqual({ value: "12.50" });
    expect(whishAmount(150000, "LBP")).toEqual({ value: "150000" });
  });
  it("rejects what Whish would reject", () => {
    expect(whishAmount(0.99, "USD")).toHaveProperty("error");
    expect(whishAmount(1.005, "USD")).toHaveProperty("error");
    expect(whishAmount(999, "LBP")).toHaveProperty("error");
    expect(whishAmount(1500.5, "LBP")).toHaveProperty("error");
    expect(whishAmount(10, "SAR")).toHaveProperty("error");
    expect(whishAmount("10", "USD")).toHaveProperty("error");
  });
});

describe("readEnvelope", () => {
  it("treats code 500 as pending, not failed", () => {
    expect(readEnvelope({ status: true, code: null, data: { a: 1 } })).toEqual({ ok: true, data: { a: 1 } });
    expect(readEnvelope({ status: false, code: 500 })).toEqual({ ok: false, pending: true, code: "500" });
    expect(readEnvelope({ status: false, code: "fail" })).toEqual({ ok: false, pending: false, code: "fail" });
  });
});

it("whishConfig defaults to Sandbox and requires the three keys", () => {
  const env = { WHISH_CHANNEL: "1", WHISH_SECRET: "s", WHISH_WEBSITE_URL: "site.example" } as Record<string, string>;
  expect(whishConfig((k) => env[k]).baseUrl).toBe(WHISH_SANDBOX);
  expect(whishConfig((k) => env[k]).appUrl).toBe("https://site.example");
  expect(whishConfig((k) => ({ ...env, WHISH_RETURN_URL: "https://app.example/" })[k]).appUrl).toBe("https://app.example");
  expect(() => whishConfig(() => undefined)).toThrow();
});

// A tiny stand-in for the service client: one whish_payments row, one wallet, and wallet_apply.
function fakeAdmin(status = "created") {
  const row = { client_id: "c1", amount: 25, currency: "USD", status };
  const credits: unknown[] = [];
  const chain = (table: string) => {
    const q: Record<string, unknown> = {
      select: () => q,
      eq: () => q,
      update: (v: { status: string }) => ((row.status = v.status), q),
      maybeSingle: async () => ({ data: table === "whish_payments" ? row : null }),
      single: async () => ({ data: { currency: "USD" } }),
    };
    return q;
  };
  const admin = {
    from: chain,
    rpc: async (_fn: string, args: unknown) => (credits.push(args), { data: [{ out_balance: 25, out_duplicate: false }], error: null }),
  };
  return { admin: admin as never, row, credits };
}

const cfg = { baseUrl: "https://x", channel: "1", secret: "s", websiteUrl: "site", appUrl: "https://site", userAgent: "t" };
const whishSays = (collectStatus: string) =>
  vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ status: true, code: null, data: { collectStatus } }))));

describe("settleWhish", () => {
  afterEach(() => vi.unstubAllGlobals());

  it("credits the stored amount once Whish says success", async () => {
    whishSays("success");
    const { admin, row, credits } = fakeAdmin();
    expect(await settleWhish(admin, cfg, "id-1")).toBe("success");
    expect(credits).toEqual([expect.objectContaining({ p_client: "c1", p_amount: 25, p_provider: "whish", p_provider_ref: "id-1" })]);
    expect(row.status).toBe("success");
  });

  it("credits nothing while pending, and nothing twice", async () => {
    whishSays("pending");
    const open = fakeAdmin();
    expect(await settleWhish(open.admin, cfg, "id-2")).toBe("created");
    expect(open.credits).toHaveLength(0);

    whishSays("success");
    const done = fakeAdmin("success");
    expect(await settleWhish(done.admin, cfg, "id-3")).toBe("success");
    expect(done.credits).toHaveLength(0);
  });
});
