import type { ReactNode } from "react";
import { useTranslation } from "react-i18next";

// The strategy is model output: be forgiving about its exact shape.
const text = (v: unknown): string => {
  if (v == null) return "";
  if (typeof v === "string" || typeof v === "number") return String(v);
  if (Array.isArray(v)) return v.map(text).filter(Boolean).join(" · ");
  if (typeof v === "object") return Object.values(v as Record<string, unknown>).map(text).filter(Boolean).join(" — ");
  return "";
};
const list = (v: unknown): unknown[] => (Array.isArray(v) ? v : v ? [v] : []);

const Block = ({ title, children }: { title: string; children: ReactNode }) => (
  <section className="space-y-3"><h3 className="text-xl font-semibold">{title}</h3>{children}</section>
);

const Box = ({ children }: { children: ReactNode }) => (
  <div className="rounded-2xl border bg-card p-4 text-base leading-relaxed">{children}</div>
);

export const StrategyView = ({ content }: { content: Record<string, unknown> }) => {
  const { t } = useTranslation("studio");
  return (
    <div className="space-y-8">
      <Block title={t("strategy.goals")}>
        <ul className="list-disc ps-6 space-y-1 text-base">{list(content.goals).map((g, i) => <li key={i}>{text(g)}</li>)}</ul>
      </Block>
      <Block title={t("strategy.audience")}><Box>{text(content.audience)}</Box></Block>
      <Block title={t("strategy.themes")}>
        <div className="grid gap-3 sm:grid-cols-3">
          {list(content.themes).map((th, i) => <Box key={i}>{text(th)}</Box>)}
        </div>
      </Block>
      {content.rhythm != null && <Block title={t("strategy.rhythm")}><Box>{text(content.rhythm)}</Box></Block>}
      <Block title={t("strategy.calendar")}>
        <div className="grid gap-3 sm:grid-cols-2">
          {list(content.calendar).map((w, i) => (
            <Box key={i}>
              <div className="font-semibold mb-1">{t("strategy.week", { n: i + 1 })}</div>
              {text(w)}
            </Box>
          ))}
        </div>
      </Block>
    </div>
  );
};
