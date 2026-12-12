import type { SupabaseClient } from "https://esm.sh/@supabase/supabase-js@2";
import { creditFromPayment } from "./walletProviders.ts";

// Whish Pay (developers.whish.money, v2.0.0): the payer pays on a Whish-hosted link; Whish then calls our
// callback by GET with only the query string we gave it. The callback is just a signal: the money is credited
// only after Get payment status says "success", and wallet_apply credits a given externalId once.

export const WHISH_SANDBOX = "https://partner.api.sbx.whish.money/itel-service/api";
export type WhishCurrency = "USD" | "LBP";
export type CollectStatus = "pending" | "success" | "failed" | "refunded" | "unknown";

export interface WhishConfig {
  baseUrl: string;
  channel: string;
  secret: string;
  websiteUrl: string; // exactly as Whish issued it (sent as a header)
  appUrl: string; // the live site the payer returns to (WHISH_RETURN_URL, else https://<websiteUrl>)
  userAgent: string;
}

export function whishConfig(env: (k: string) => string | undefined): WhishConfig {
  const channel = env("WHISH_CHANNEL"), secret = env("WHISH_SECRET"), websiteUrl = env("WHISH_WEBSITE_URL");
  if (!channel || !secret || !websiteUrl) throw new Error("Whish Pay is not configured");
  return {
    baseUrl: (env("WHISH_BASE_URL") || WHISH_SANDBOX).replace(/\/$/, ""),
    channel,
    secret,
    websiteUrl,
    appUrl: (env("WHISH_RETURN_URL") || `https://${websiteUrl.replace(/^https?:\/\//, "")}`).replace(/\/$/, ""),
    userAgent: env("WHISH_USER_AGENT") || `WOB/1.0 (https://${websiteUrl.replace(/^https?:\/\//, "")})`,
  };
}

const LIMITS: Record<WhishCurrency, { min: number; max: number; decimals: number }> = {
  USD: { min: 1, max: 10000, decimals: 2 },
  LBP: { min: 1000, max: 1_000_000_000, decimals: 0 },
};

// Whish wants the amount as a JSON string. USD: min 1.00, up to 2 decimals. LBP: min 1000, no decimals.
export function whishAmount(amount: unknown, currency: string): { value: string } | { error: string } {
  const l = LIMITS[currency as WhishCurrency];
  if (!l) return { error: "Whish Pay accepts USD or LBP wallets only" };
  if (typeof amount !== "number" || !Number.isFinite(amount)) return { error: "Enter an amount" };
  const scale = 10 ** l.decimals;
  if (Math.abs(Math.round(amount * scale) - amount * scale) > 1e-6)
    return { error: l.decimals ? "Use at most two decimal places" : "LBP amounts take no decimals" };
  if (amount < l.min) return { error: `The minimum is ${l.min} ${currency}` };
  if (amount > l.max) return { error: `The most at once is ${l.max} ${currency}` };
  return { value: amount.toFixed(l.decimals) };
}

interface Envelope {
  status?: boolean;
  code?: string | number | null;
  data?: Record<string, unknown> | null;
}

// Every Whish call returns HTTP 200; the outcome is in status + code. code 500 = outcome unknown, not failed.
export function readEnvelope(e: Envelope): { ok: true; data: Record<string, unknown> } | { ok: false; pending: boolean; code: string } {
  if (e?.status === true) return { ok: true, data: e.data ?? {} };
  const code = String(e?.code ?? "unknown");
  return { ok: false, pending: code === "500", code };
}

async function call(cfg: WhishConfig, path: string, body: unknown) {
  const res = await fetch(cfg.baseUrl + path, {
    method: "POST",
    headers: {
      channel: cfg.channel,
      secret: cfg.secret,
      websiteUrl: cfg.websiteUrl,
      "User-Agent": cfg.userAgent,
      "Content-Type": "application/json",
    },
    body: JSON.stringify(body),
  });
  // A 403 HTML page means a rejected (e.g. non-public) URL; anything non-JSON is a failure we can't read.
  const parsed = await res.json().catch(() => null);
  if (!parsed) throw new Error(`Whish answered HTTP ${res.status} without JSON`);
  return readEnvelope(parsed);
}

export async function createWhishPayment(
  cfg: WhishConfig,
  p: { amount: string; currency: WhishCurrency; externalId: string; invoice: string; callbackBase: string; returnUrl: string },
): Promise<string> {
  const q = `externalId=${encodeURIComponent(p.externalId)}`;
  const r = await call(cfg, "/payment/whish", {
    amount: p.amount,
    currency: p.currency,
    invoice: p.invoice,
    externalId: p.externalId,
    successCallbackUrl: `${p.callbackBase}?${q}`,
    failureCallbackUrl: `${p.callbackBase}?${q}`,
    successRedirectUrl: `${p.returnUrl}?whish=${encodeURIComponent(p.externalId)}`,
    failureRedirectUrl: `${p.returnUrl}?whish=${encodeURIComponent(p.externalId)}`,
  });
  if (!r.ok) throw new Error(`Whish create failed: ${r.code}`);
  const url = r.data.collectUrl;
  if (typeof url !== "string" || !url.startsWith("https://")) throw new Error("Whish returned no payment link");
  return url;
}

// null = Whish couldn't say right now (code 500 / transient); try again later.
export async function whishStatus(cfg: WhishConfig, currency: WhishCurrency, externalId: string): Promise<CollectStatus | null> {
  const r = await call(cfg, "/payment/collect/status", { currency, externalId });
  if (!r.ok) {
    // Create never went through under this id: nothing can ever be paid on it.
    if (r.code === "external_id.not_exists" || r.code === "collect.not_exists") return "failed";
    return null;
  }
  const s = r.data.collectStatus;
  return s === "pending" || s === "success" || s === "failed" || s === "refunded" ? s : "unknown";
}

// Checks one payment with Whish and credits the wallet if it was paid. Safe to call any number of times, from
// the callback and from the wallet page: the row only moves forward and wallet_apply dedupes by externalId.
export async function settleWhish(
  admin: SupabaseClient,
  cfg: WhishConfig,
  externalId: string,
): Promise<"created" | "success" | "failed" | null> {
  const { data: row } = await admin
    .from("whish_payments")
    .select("client_id, amount, currency, status")
    .eq("external_id", externalId)
    .maybeSingle<{ client_id: string; amount: number | string; currency: WhishCurrency; status: string }>();
  if (!row) return null;
  if (row.status !== "created") return row.status as "success" | "failed";

  const status = await whishStatus(cfg, row.currency, externalId);
  if (status === "success") {
    const { data: w } = await admin.from("wallets").select("currency").eq("client_id", row.client_id).single();
    await creditFromPayment(
      admin,
      { provider: "whish", providerRef: externalId, clientId: row.client_id, amount: Number(row.amount), currency: row.currency },
      w?.currency ?? "",
    );
    await admin.from("whish_payments").update({ status: "success", settled_at: new Date().toISOString() })
      .eq("external_id", externalId).eq("status", "created");
    return "success";
  }
  if (status === "failed") {
    await admin.from("whish_payments").update({ status: "failed", settled_at: new Date().toISOString() })
      .eq("external_id", externalId).eq("status", "created");
    return "failed";
  }
  return "created"; // pending / unknown / Whish unsure: leave it open
}
