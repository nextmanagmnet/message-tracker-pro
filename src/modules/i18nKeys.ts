/** Flatten a nested locale object into { "a.b.c": value } (leaf values only). */
export function flattenKeys(obj: unknown, prefix = ""): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  if (obj === null || typeof obj !== "object" || Array.isArray(obj)) {
    if (prefix) out[prefix] = obj;
    return out;
  }
  for (const [k, v] of Object.entries(obj as Record<string, unknown>)) {
    Object.assign(out, flattenKeys(v, prefix ? `${prefix}.${k}` : k));
  }
  return out;
}

const AR_ONLY_PLURAL = /_(zero|two|few|many)$/;

/**
 * Keys present in en but not ar (missing) and in ar but not en (extra).
 * Arabic has extra i18next plural forms (_zero/_two/_few/_many); those are not
 * "extra" when en has the matching `<base>_other`.
 */
export function diffKeys(en: unknown, ar: unknown): { missing: string[]; extra: string[] } {
  const e = Object.keys(flattenKeys(en));
  const a = Object.keys(flattenKeys(ar));
  const aSet = new Set(a);
  const eSet = new Set(e);
  const isArPlural = (k: string) => AR_ONLY_PLURAL.test(k) && eSet.has(k.replace(AR_ONLY_PLURAL, "_other"));
  return {
    missing: e.filter((k) => !aSet.has(k)).sort(),
    extra: a.filter((k) => !eSet.has(k) && !isArPlural(k)).sort(),
  };
}

/** Heuristic: an ar value that equals a long Latin-only English sentence was likely not translated. */
export function looksUntranslated(enValue: unknown, arValue: unknown): boolean {
  if (typeof arValue !== "string") return false;
  if (arValue.trim() === "") return typeof enValue === "string" && enValue.trim() !== "";
  return (
    arValue === enValue &&
    arValue.length > 25 &&
    arValue.includes(" ") &&
    /^[A-Za-z\s.,!?'"’:;()\-–—&/0-9{}%]+$/.test(arValue) &&
    /[A-Za-z]/.test(arValue)
  );
}
