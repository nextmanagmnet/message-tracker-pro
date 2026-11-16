import { vi } from "vitest";
vi.hoisted(() => { Object.assign(globalThis, { document: { documentElement: {} }, localStorage: { getItem: () => null, setItem: () => {} } }); });
import { describe, expect, it } from "vitest";
import { renderToString } from "react-dom/server";
import { MemoryRouter } from "react-router-dom";
import { I18nextProvider } from "react-i18next";
import i18n from "@/i18n";
import Legal from "./Legal";

describe("Legal pages", () => {
  for (const lang of ["en", "ar"]) {
    for (const kind of ["privacy", "terms", "deletion"] as const) {
      it(`${kind} renders sections in ${lang}`, async () => {
        await i18n.changeLanguage(lang);
        const html = renderToString(<I18nextProvider i18n={i18n}><MemoryRouter><Legal kind={kind} /></MemoryRouter></I18nextProvider>);
        expect(html).toContain("nextmanagmnet@gmail.com");
        expect((html.match(/<section/g) ?? []).length).toBeGreaterThanOrEqual(4);
      });
    }
  }
});
