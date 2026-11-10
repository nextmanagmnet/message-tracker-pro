import { describe, expect, it } from "vitest";
import { diffKeys, flattenKeys, looksUntranslated } from "../modules/i18nKeys";

const en = import.meta.glob("./en/*.json", { eager: true, import: "default" });
const ar = import.meta.glob("./ar/*.json", { eager: true, import: "default" });

describe("locale parity (en vs ar)", () => {
  for (const enPath of Object.keys(en).sort()) {
    const ns = enPath.replace("./en/", "").replace(".json", "");
    const arPath = `./ar/${ns}.json`;

    it(`${ns}: ar file exists with the same keys`, () => {
      expect(ar[arPath], `missing ar locale file ${arPath}`).toBeDefined();
      const { missing, extra } = diffKeys(en[enPath], ar[arPath]);
      const msg = [
        missing.length ? `missing in ar (${missing.length}): ${missing.join(", ")}` : "",
        extra.length ? `extra in ar (${extra.length}): ${extra.join(", ")}` : "",
      ]
        .filter(Boolean)
        .join("\n");
      expect(missing.length + extra.length, `${ns}:\n${msg}`).toBe(0);
    });

    it(`${ns}: ar values are translated`, () => {
      const e = flattenKeys(en[enPath]);
      const a = flattenKeys(ar[arPath] ?? {});
      const bad = Object.keys(a).filter((k) => looksUntranslated(e[k], a[k]));
      expect(bad, `${ns}: empty or untranslated ar values: ${bad.map((k) => `${k}=${JSON.stringify(a[k])}`).join(", ")}`).toEqual([]);
    });
  }
});
