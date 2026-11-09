// Pure helpers for the "approve over WhatsApp" loop: message formatting, reply parsing, phone normalization,
// and the sender interface. No network code here: the real Cloud API call is deliberately not written yet.

export type Lang = "ar" | "en";
export interface BatchItem {
  headline: string;
}

export interface WhatsAppSender {
  sendText(toE164: string, body: string): Promise<void>;
}

export class FakeWhatsAppSender implements WhatsAppSender {
  sent: { to: string; body: string }[] = [];
  async sendText(to: string, body: string) {
    this.sent.push({ to, body });
  }
}

// TODO(human): implement against the WhatsApp Cloud API per Meta's current docs (an approved template is needed
// for business-initiated messages outside the 24h window). Intentionally throws until configured.
export class CloudWhatsAppSender implements WhatsAppSender {
  async sendText(_to: string, _body: string): Promise<void> {
    throw new Error("WhatsApp sender not configured");
  }
}

const clip = (s: string, n = 80) => {
  const t = s.replace(/\s+/g, " ").trim();
  return t.length > n ? t.slice(0, n - 1) + "…" : t;
};

export function formatWeeklyBatch(items: BatchItem[], language: Lang): string {
  const lines = items.map((it, i) => `${i + 1}) ${clip(it.headline) || "-"}`);
  return language === "ar"
    ? [
        "منشورات هالأسبوع جاهزة للموافقة:",
        "",
        ...lines,
        "",
        "ردّ برقم المنشور والقرار: 1 موافق، 2 تعديل، 3 تخطي. أو اكتب «موافق الكل».",
      ].join("\n")
    : ["This week's posts are ready for approval:", "", ...lines, "", "Reply: 1 ok, 2 change, 3 skip, or ok all."].join("\n");
}

// Arabic-Indic and Persian digits to ASCII.
const toAscii = (s: string) =>
  s
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x660))
    .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x6f0));

type Action = "ok" | "skip" | "change" | "all";
const WORDS: Record<string, Action> = {
  ok: "ok", okay: "ok", yes: "ok", y: "ok", موافق: "ok", موافقه: "ok", تمام: "ok", نعم: "ok", اوكي: "ok", اوك: "ok",
  skip: "skip", تخطي: "skip",
  change: "change", edit: "change", تعديل: "change", عدل: "change",
  all: "all", الكل: "all", كلهم: "all", كل: "all",
};
const FILLER = new Set(["and", "و", "the", "post", "منشور"]);

export interface ParsedReply {
  approvals: number[];
  skips: number[];
  changes: number[];
  unknown: string[];
}

// Numbers are 1-based. Two styles: "1 ok 2 skip" (number, then decision) or "ok 1 3 skip 2" (message starts with
// the decision). "ok all" / "skip all" / bare "all" (= ok) cover every item; a lone "ok" works for a one-item batch.
// Conflicts, out-of-range numbers and unrecognised words go to `unknown`: callers must not act on a reply that has any.
export function parseReply(text: string, itemCount: number): ParsedReply {
  const res: ParsedReply = { approvals: [], skips: [], changes: [], unknown: [] };
  const norm = toAscii(String(text ?? ""))
    .toLowerCase()
    .replace(/[ً-ٟـ]/g, "")
    .replace(/[أإآ]/g, "ا")
    .replace(/ة/g, "ه")
    .replace(/ى/g, "ي");
  const tokens = norm.split(/[\s,.;:!?؟،؛()«»"'\-–—/\\]+/u).filter(Boolean);
  if (!tokens.length) return res;
  if (itemCount < 1) {
    res.unknown.push(...tokens);
    return res;
  }

  const assigned = new Map<number, Action>();
  const assign = (n: number, a: Action) => {
    if (n < 1 || n > itemCount) return void res.unknown.push(String(n));
    const prev = assigned.get(n);
    if (prev && prev !== a) res.unknown.push(`${n}:conflict`);
    assigned.set(n, a);
  };
  const everyone = (a: Action) => {
    for (let i = 1; i <= itemCount; i++) assign(i, a);
  };

  const isNum = (t: string) => /^\d{1,4}$/.test(t);
  const prefix = WORDS[tokens[0]] !== undefined && WORDS[tokens[0]] !== "all";
  let pending: number[] = []; // postfix style: numbers waiting for their decision
  let current: Action | null = null; // prefix style: decision that following numbers belong to

  for (let i = 0; i < tokens.length; i++) {
    const t = tokens[i];
    const w = WORDS[t];
    if (w === undefined && FILLER.has(t)) continue;
    if (isNum(t)) {
      if (!prefix) pending.push(Number(t));
      else if (current) assign(Number(t), current);
      else res.unknown.push(t);
    } else if (w === "all") {
      everyone(current ?? "ok");
      current = null;
      pending = [];
    } else if (w) {
      const nextIsAll = WORDS[tokens[i + 1]] === "all";
      if (prefix) current = w;
      else if (pending.length) pending.forEach((n) => assign(n, w));
      else if (nextIsAll) current = w;
      else if (tokens.length === 1 && itemCount === 1) assign(1, w);
      else res.unknown.push(t);
      if (prefix && tokens.length === 1 && itemCount === 1) assign(1, w);
      if (!prefix) pending = [];
    } else res.unknown.push(t);
  }
  res.unknown.push(...pending.map(String)); // numbers that never got a decision
  if (!assigned.size && !res.unknown.length) res.unknown.push(...tokens); // e.g. a bare "ok" for several items

  for (const [n, a] of [...assigned].sort((x, y) => x[0] - y[0])) {
    if (a === "ok") res.approvals.push(n);
    else if (a === "skip") res.skips.push(n);
    else if (a === "change") res.changes.push(n);
  }
  return res;
}

// E.164 for numbers typed by people. Accepts +..., 00..., or local numbers (leading 0 dropped, default country code
// prepended). Lebanon (961) is the default. Returns null when it cannot be valid (E.164 is at most 15 digits).
export function normalizePhone(raw: string, defaultCc = "961"): string | null {
  const s = toAscii(String(raw ?? "")).trim();
  if (!s) return null;
  let digits = s.replace(/\D/g, "");
  if (!s.startsWith("+")) {
    if (digits.startsWith("00")) digits = digits.slice(2);
    else digits = defaultCc + digits.replace(/^0+/, "");
  }
  // "+961 (0)3 123 456": stray trunk zero right after the country code.
  if (digits.startsWith(defaultCc + "0")) digits = defaultCc + digits.slice(defaultCc.length + 1);
  if (!/^[1-9]\d{7,14}$/.test(digits)) return null;
  // Lebanon subscriber numbers are 7 or 8 digits.
  if (digits.startsWith("961") && !/^961\d{7,8}$/.test(digits)) return null;
  return "+" + digits;
}
