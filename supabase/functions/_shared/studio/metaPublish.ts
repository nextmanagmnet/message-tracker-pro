// Meta Marketing API skeleton for Studio promotions: campaign -> ad set -> creative -> ad.
// Everything is created PAUSED; the ad, ad set and campaign are switched on only by activate(), which studio-launch
// calls after the customer's explicit approve-and-launch click. The access token stays server-side and is never logged.
// NOT verified against a live ad account yet: test with a Meta test ad account before real use.

export const META_GRAPH = "https://graph.facebook.com/v21.0";

export class MetaNotConfiguredError extends Error {}
export class MetaApiError extends Error {}

export type Objective = "messages" | "traffic" | "awareness";

export interface MetaAudience {
  country: string;
  cities?: string[]; // ponytail: country-level targeting only; Meta needs city keys from its search API
  age_min: number;
  age_max: number;
  gender: "all" | "female" | "male";
}

export interface MetaPromotion {
  name: string;
  objective: Objective;
  dailyBudgetUsd: number;
  days: number;
  audience: MetaAudience;
  imageUrl: string;
  message: string; // the ad text
  headline: string;
  pageId: string;
}

export const META_MAX_DAILY_BUDGET = 1000; // same as the studio_promotions check

/** Null when the budget is allowed, else a plain-language reason. cap defaults to the table's own cap. */
export function budgetProblem(daily: number, days: number, cap = META_MAX_DAILY_BUDGET): string | null {
  if (!Number.isFinite(daily) || daily <= 0) return "The daily budget is missing";
  if (daily > cap) return `The daily budget is above the allowed maximum of ${cap} dollars`;
  if (!Number.isInteger(days) || days < 1 || days > 90) return "The number of days must be between 1 and 90";
  return null;
}

const OBJECTIVE = { messages: "OUTCOME_ENGAGEMENT", traffic: "OUTCOME_TRAFFIC", awareness: "OUTCOME_AWARENESS" } as const;
const OPTIMIZATION = { messages: "CONVERSATIONS", traffic: "LINK_CLICKS", awareness: "REACH" } as const;

export function campaignBody(p: MetaPromotion) {
  return { name: p.name, objective: OBJECTIVE[p.objective], status: "PAUSED", special_ad_categories: [] as string[] };
}

export function targeting(a: MetaAudience) {
  const genders = a.gender === "male" ? [1] : a.gender === "female" ? [2] : undefined;
  return {
    geo_locations: { countries: [a.country.toUpperCase()] },
    age_min: a.age_min,
    age_max: a.age_max,
    ...(genders ? { genders } : {}),
  };
}

export function adSetBody(p: MetaPromotion, campaignId: string, now: Date) {
  const end = new Date(now.getTime() + p.days * 86_400_000);
  return {
    name: p.name,
    campaign_id: campaignId,
    daily_budget: Math.round(p.dailyBudgetUsd * 100), // minor units; assumes a USD ad account
    billing_event: "IMPRESSIONS",
    optimization_goal: OPTIMIZATION[p.objective],
    bid_strategy: "LOWEST_COST_WITHOUT_CAP",
    targeting: targeting(p.audience),
    start_time: now.toISOString(),
    end_time: end.toISOString(),
    status: "PAUSED",
    ...(p.objective === "messages" ? { destination_type: "MESSENGER", promoted_object: { page_id: p.pageId } } : {}),
  };
}

export function creativeBody(p: MetaPromotion) {
  return {
    name: p.name,
    object_story_spec: {
      page_id: p.pageId,
      link_data: {
        picture: p.imageUrl,
        message: p.message,
        name: p.headline,
        link: `https://www.facebook.com/${p.pageId}`,
        call_to_action: { type: p.objective === "messages" ? "MESSAGE_PAGE" : "LEARN_MORE" },
      },
    },
  };
}

export function adBody(p: MetaPromotion, adSetId: string, creativeId: string) {
  return { name: p.name, adset_id: adSetId, creative: { creative_id: creativeId }, status: "PAUSED" };
}

export interface MetaCreds {
  adAccountId: string; // "act_123" or "123"
  accessToken: string | null | undefined;
}

export interface MetaIds {
  campaignId: string;
  adSetId: string;
  creativeId: string;
  adId: string;
}

type Fetch = typeof fetch;

async function post(f: Fetch, token: string, path: string, body: Record<string, unknown>): Promise<string> {
  const res = await f(`${META_GRAPH}/${path}`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Authorization: `Bearer ${token}` },
    body: JSON.stringify(body),
    signal: AbortSignal.timeout(20_000),
  });
  const j = (await res.json().catch(() => ({}))) as { id?: string; success?: boolean; error?: { message?: string } };
  // Only Meta's own message is surfaced; the request (which carries the token) is never included.
  if (!res.ok || (!j.id && !j.success)) throw new MetaApiError(`Meta: ${j.error?.message ?? `request failed (${res.status})`}`);
  return j.id ?? "";
}

const actPath = (id: string) => (id.startsWith("act_") ? id : `act_${id}`);

/** Creates all four objects PAUSED. Throws MetaNotConfiguredError when there is no token, ad account or Page. */
export async function createPausedAd(creds: MetaCreds, p: MetaPromotion, f: Fetch = fetch, now = new Date()): Promise<MetaIds> {
  if (!creds.accessToken || !creds.adAccountId) throw new MetaNotConfiguredError("Connect a Meta ad account first");
  if (!p.pageId) throw new MetaNotConfiguredError("Choose the Facebook Page the ad should run from");
  const problem = budgetProblem(p.dailyBudgetUsd, p.days);
  if (problem) throw new MetaApiError(problem);
  const t = creds.accessToken;
  const acct = actPath(creds.adAccountId);
  const campaignId = await post(f, t, `${acct}/campaigns`, campaignBody(p));
  const adSetId = await post(f, t, `${acct}/adsets`, adSetBody(p, campaignId, now));
  const creativeId = await post(f, t, `${acct}/adcreatives`, creativeBody(p));
  const adId = await post(f, t, `${acct}/ads`, adBody(p, adSetId, creativeId));
  return { campaignId, adSetId, creativeId, adId };
}

/** Switches the ad, ad set and campaign on. Call only after the customer's explicit launch click. */
export async function activate(creds: MetaCreds, ids: MetaIds, f: Fetch = fetch): Promise<void> {
  if (!creds.accessToken) throw new MetaNotConfiguredError("Connect a Meta ad account first");
  for (const id of [ids.adId, ids.adSetId, ids.campaignId]) await post(f, creds.accessToken, id, { status: "ACTIVE" });
}
