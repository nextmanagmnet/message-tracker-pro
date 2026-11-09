import type { ModuleId } from "@/modules/registry";

export type PromoPlatform = "tiktok" | "meta";
export type PromoObjective = "messages" | "traffic" | "awareness";
export type PromoGender = "all" | "female" | "male";

export interface PromoAudience {
  country: string;
  cities: string[];
  age_min: number;
  age_max: number;
  gender: PromoGender;
}

export const BUDGET_MIN = 1;
export const BUDGET_MAX = 1000; // matches the DB check
export const DAYS_MIN = 1;
export const DAYS_MAX = 90;

export const defaultAudience: PromoAudience = { country: "", cities: [], age_min: 18, age_max: 45, gender: "all" };

/**
 * ASSUMPTION: rough people reached per 1 USD of spend (low, high). NOT measured data and not a promise;
 * real results depend on country, creative and competition. Replace with the ads team's own numbers.
 */
export const REACH_PER_USD_ASSUMPTION: Record<PromoObjective, readonly [number, number]> = {
  awareness: [150, 600],
  traffic: [60, 250],
  messages: [30, 120],
};

const isInt = (n: unknown): n is number => typeof n === "number" && Number.isInteger(n);

export function validBudget(n: number): boolean {
  return Number.isFinite(n) && n >= BUDGET_MIN && n <= BUDGET_MAX;
}
export function validDays(n: number): boolean {
  return isInt(n) && n >= DAYS_MIN && n <= DAYS_MAX;
}

/** Total in USD, rounded to cents. NaN when budget or days are invalid. */
export function totalSpend(daily: number, days: number): number {
  if (!validBudget(daily) || !validDays(days)) return NaN;
  return Math.round(daily * days * 100) / 100;
}

export interface ReachRange { low: number; high: number; bucket: "small" | "medium" | "large" }

/** Rough range, rounded so it never looks precise. bucket picks the plain-language wording key. */
export function reachRange(daily: number, days: number, objective: PromoObjective): ReachRange | null {
  const total = totalSpend(daily, days);
  if (Number.isNaN(total)) return null;
  const [lo, hi] = REACH_PER_USD_ASSUMPTION[objective];
  const round = (n: number) => (n >= 1000 ? Math.round(n / 100) * 100 : Math.round(n / 10) * 10);
  const low = round(total * lo);
  const high = round(total * hi);
  const bucket = high < 5_000 ? "small" : high < 50_000 ? "medium" : "large";
  return { low, high, bucket };
}

/** Returns error keys (studioPromote:errors.<key>); empty = valid. */
export function audienceErrors(a: PromoAudience): string[] {
  const e: string[] = [];
  if (!/^[A-Za-z]{2}$/.test(a.country.trim())) e.push("country");
  if (a.cities.length > 10 || a.cities.some((c) => !c.trim() || c.length > 80)) e.push("cities");
  if (!isInt(a.age_min) || !isInt(a.age_max) || a.age_min < 13 || a.age_max > 65 || a.age_min > a.age_max) e.push("age");
  if (!["all", "female", "male"].includes(a.gender)) e.push("gender");
  return e;
}

export function normalizeAudience(a: PromoAudience): PromoAudience {
  return { ...a, country: a.country.trim().toUpperCase(), cities: a.cities.map((c) => c.trim()).filter(Boolean) };
}

export function parseCities(text: string): string[] {
  return text.split(/[,،\n]/).map((c) => c.trim()).filter(Boolean);
}

/** The direct launcher exists only for customers who also have the ads product. */
export function canLaunchDirectly(modules: readonly ModuleId[]): boolean {
  return modules.includes("ads");
}
