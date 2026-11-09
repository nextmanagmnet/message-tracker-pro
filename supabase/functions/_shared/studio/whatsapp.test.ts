import { describe, expect, it } from "vitest";
import { CloudWhatsAppSender, FakeWhatsAppSender, formatWeeklyBatch, normalizePhone, parseReply } from "./whatsapp";

const r = (a: number[] = [], s: number[] = [], c: number[] = [], u: string[] = []) => ({
  approvals: a,
  skips: s,
  changes: c,
  unknown: u,
});

describe("formatWeeklyBatch", () => {
  it("numbers items in Arabic and English", () => {
    const items = [{ headline: "عرض الغداء" }, { headline: "Test headline" }];
    const ar = formatWeeklyBatch(items, "ar");
    expect(ar).toContain("1) عرض الغداء");
    expect(ar).toContain("2) Test headline");
    expect(ar).toContain("موافق الكل");
    expect(formatWeeklyBatch(items, "en")).toContain("ok all");
  });
  it("clips long and multi-line headlines", () => {
    const m = formatWeeklyBatch([{ headline: "x\n\ny".repeat(100) }], "en");
    expect(m.split("\n")[2].length).toBeLessThanOrEqual(90);
    expect(m.split("\n")[2]).not.toContain("\n");
  });
});

describe("parseReply", () => {
  it("parses number-then-decision", () => {
    expect(parseReply("1 ok, 2 change, 3 skip", 3)).toEqual(r([1], [3], [2]));
  });
  it("parses Arabic words and Arabic-Indic digits", () => {
    expect(parseReply("١ موافق ٢ تعديل ٣ تخطي", 3)).toEqual(r([1], [3], [2]));
    expect(parseReply("1 تمام و 2 نعم", 2)).toEqual(r([1, 2]));
  });
  it("parses decision-then-numbers and grouped numbers", () => {
    expect(parseReply("ok 1 3 skip 2", 3)).toEqual(r([1, 3], [2]));
    expect(parseReply("1,2 ok", 3)).toEqual(r([1, 2]));
  });
  it("handles all", () => {
    expect(parseReply("ok all", 3)).toEqual(r([1, 2, 3]));
    expect(parseReply("موافق الكل", 2)).toEqual(r([1, 2]));
    expect(parseReply("ALL", 2)).toEqual(r([1, 2]));
    expect(parseReply("skip all", 2)).toEqual(r([], [1, 2]));
  });
  it("accepts a lone ok only for one item", () => {
    expect(parseReply("ok", 1)).toEqual(r([1]));
    expect(parseReply("ok", 3).approvals).toEqual([]);
    expect(parseReply("ok", 3).unknown).toEqual(["ok"]);
  });
  it("flags nasty input instead of guessing", () => {
    expect(parseReply("", 3)).toEqual(r());
    expect(parseReply("   \n ", 3)).toEqual(r());
    expect(parseReply("hello there", 3).unknown).toEqual(["hello", "there"]);
    expect(parseReply("9 ok", 3).unknown).toEqual(["9"]);
    expect(parseReply("0 ok", 3).approvals).toEqual([]);
    expect(parseReply("1 ok 1 skip", 3).unknown).toContain("1:conflict");
    expect(parseReply("1 2", 3).unknown).toEqual(["1", "2"]);
    expect(parseReply("1 ok", 0).approvals).toEqual([]);
    expect(parseReply("1 ok 2 maybe", 3).unknown).toEqual(["maybe", "2"]);
    expect(parseReply(undefined as unknown as string, 3)).toEqual(r());
  });
});

describe("normalizePhone", () => {
  it("normalizes Lebanese numbers", () => {
    expect(normalizePhone("03 123 456")).toBe("+9613123456");
    expect(normalizePhone("71 123 456")).toBe("+96171123456");
    expect(normalizePhone("+961 3 123 456")).toBe("+9613123456");
    expect(normalizePhone("00961 71-123-456")).toBe("+96171123456");
    expect(normalizePhone("+961 (0)3 123 456")).toBe("+9613123456");
    expect(normalizePhone("٠٣ ١٢٣ ٤٥٦")).toBe("+9613123456");
  });
  it("keeps other international numbers", () => {
    expect(normalizePhone("+44 7700 900123")).toBe("+447700900123");
    expect(normalizePhone("0044 7700 900123")).toBe("+447700900123");
  });
  it("rejects junk", () => {
    for (const bad of ["", "abc", "123", "+", "0", "+1234567890123456", "+961 12", "+9611234567890"])
      expect(normalizePhone(bad)).toBeNull();
    expect(normalizePhone(null as unknown as string)).toBeNull();
  });
});

describe("senders", () => {
  it("fake records, cloud throws not configured", async () => {
    const f = new FakeWhatsAppSender();
    await f.sendText("+9613123456", "hi");
    expect(f.sent).toEqual([{ to: "+9613123456", body: "hi" }]);
    await expect(new CloudWhatsAppSender().sendText("+9613123456", "hi")).rejects.toThrow("not configured");
  });
});
