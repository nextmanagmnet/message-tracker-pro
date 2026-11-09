import { describe, expect, it } from "vitest";
import { assertConsent, buildUgcScriptPrompt, clampDuration, disclosureFor, getAvatarProvider, parseUgcScript } from "./ugc";

const ar = (n: number) => Array.from({ length: n }, (_, i) => `كلمة${i}`).join(" ");
const good = (n: number) => JSON.stringify({ hook: ar(6), body: ar(n), cta: ar(6) });

describe("ugc script", () => {
  it("prompt forbids invented customers and claims", () => {
    const { system, user } = buildUgcScriptPrompt({ name: "Test Brand" }, "fake product", "warm", "levantine", 30);
    expect(system).toMatch(/never a real customer/);
    expect(system).toMatch(/Do NOT invent customer names/);
    expect(system).toMatch(/medical/);
    expect(user).toContain("Test Brand");
  });
  it("clamps duration to 15-45", () => {
    expect(clampDuration(5)).toBe(15);
    expect(clampDuration(99)).toBe(45);
  });
  it("accepts a script that fits the duration", () => {
    expect(parseUgcScript(good(48), "msa", 30).cta).toBeTruthy();
  });
  it("rejects too long and too short", () => {
    expect(() => parseUgcScript(good(200), "msa", 30)).toThrow(/too long/);
    expect(() => parseUgcScript(good(2), "msa", 30)).toThrow(/too short/);
  });
  it("rejects claims and fake-customer phrases", () => {
    const bad = (body: string) => JSON.stringify({ hook: ar(6), body: body + " " + ar(40), cta: ar(6) });
    expect(() => parseUgcScript(bad("results guaranteed 100%"), "msa", 30)).toThrow(/claim/);
    expect(() => parseUgcScript(bad("اسمي سارة"), "msa", 30)).toThrow(/claim/);
    expect(() => parseUgcScript(bad("this cures everything"), "english", 30)).toThrow(/claim/);
  });
  it("rejects bad JSON", () => {
    expect(() => parseUgcScript("nope", "msa", 30)).toThrow(/not valid JSON/);
  });
});

describe("disclosure, consent, provider", () => {
  it("always asks for the AI label, even for unknown platforms", () => {
    expect(disclosureFor("TikTok").aiGeneratedLabel).toBe(true);
    expect(disclosureFor("somewhere").aiGeneratedLabel).toBe(true);
    expect(disclosureFor("tiktok").verified).toBe(false);
  });
  const ch = { id: "c1", agency_id: "a1", consent_id: "k1" };
  const k = { id: "k1", agency_id: "a1", revoked_at: null };
  it("assertConsent passes only for a live matching consent", () => {
    expect(() => assertConsent(ch, k)).not.toThrow();
    expect(() => assertConsent(ch, { ...k, revoked_at: "2026-01-01" })).toThrow("CONSENT_REVOKED");
    expect(() => assertConsent(ch, { ...k, agency_id: "a2" })).toThrow("CONSENT_REQUIRED");
    expect(() => assertConsent(ch, null)).toThrow("CONSENT_REQUIRED");
    expect(() => assertConsent(null, k)).toThrow("CHARACTER_NOT_FOUND");
  });
  it("provider: fake by default, real throws not configured", async () => {
    const req = { script: { hook: "a", body: "b", cta: "c" }, dialect: "msa" as const, durationSec: 30, quality: "fast" as const };
    expect((await getAvatarProvider(() => undefined).render(req)).placeholder).toBe(true);
    expect(() => getAvatarProvider(() => "acme").render(req)).toThrow(/not configured/);
  });
});
