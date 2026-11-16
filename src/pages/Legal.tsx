import { Link } from "react-router-dom";
import { useTranslation } from "react-i18next";

type Kind = "privacy" | "terms" | "deletion";
interface Section {
  h: string;
  p: string;
}

/** Public legal pages (no login). Text lives in the "legal" locale files. */
export default function Legal({ kind }: { kind: Kind }) {
  const { t } = useTranslation("legal");
  const sections = t(`${kind}.sections`, { returnObjects: true }) as Section[];
  return (
    <main className="mx-auto max-w-3xl px-4 py-10">
      <Link to="/" className="text-sm text-muted-foreground underline underline-offset-4">{t("back")}</Link>
      <h1 className="mt-6 text-3xl font-semibold">{t(`${kind}.title`)}</h1>
      <p className="mt-1 text-sm text-muted-foreground">{t("updated")}</p>
      <div className="mt-8 space-y-6">
        {Array.isArray(sections) && sections.map((s) => (
          <section key={s.h}>
            <h2 className="text-lg font-semibold">{s.h}</h2>
            <p className="mt-1 leading-7 text-muted-foreground">{s.p}</p>
          </section>
        ))}
      </div>
      <p className="mt-10 border-t pt-4 text-sm">{t("contactLine")}</p>
    </main>
  );
}
