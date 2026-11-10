import type { ReactNode } from "react";
import { useTranslation } from "react-i18next";
import type { CalendarItem, Strategy } from "../../../supabase/functions/_shared/studio/strategy";

// Renders the Strategy that studio-strategy stores (validated by parseStrategy). Stored jsonb is still read
// defensively so an odd or older row shows what it can instead of crashing.
const str = (v: unknown): string => (typeof v === "string" ? v : typeof v === "number" ? String(v) : "");
const strs = (v: unknown): string[] => (Array.isArray(v) ? v.map(str).filter(Boolean) : []);

function toStrategy(c: Record<string, unknown>): Strategy {
  const calendar: CalendarItem[] = Array.isArray(c.calendar)
    ? c.calendar
        .filter((x): x is Record<string, unknown> => !!x && typeof x === "object")
        .map((x, i) => ({
          week: Number.isInteger(x.week) ? (x.week as number) : Math.floor(i / 3) + 1,
          day: str(x.day), theme: str(x.theme), format: str(x.format), idea: str(x.idea),
        }))
    : [];
  const themes = strs(c.themes);
  return {
    goals: strs(c.goals),
    audience: str(c.audience),
    themes: [themes[0] ?? "", themes[1] ?? "", themes[2] ?? ""],
    postingRhythm: str(c.postingRhythm ?? c.rhythm),
    calendar,
  };
}

const Block = ({ title, children }: { title: string; children: ReactNode }) => (
  <section className="space-y-3"><h3 className="text-xl font-semibold">{title}</h3>{children}</section>
);

const Box = ({ children }: { children: ReactNode }) => (
  <div className="rounded-2xl border bg-card p-4 text-base leading-relaxed">{children}</div>
);

export const StrategyView = ({ content }: { content: Record<string, unknown> }) => {
  const { t } = useTranslation("studio");
  const s = toStrategy(content);
  const weeks = [...new Set(s.calendar.map((c) => c.week))].sort((a, b) => a - b);
  const themes = s.themes.filter(Boolean);
  return (
    <div className="space-y-8">
      {s.goals.length > 0 && (
        <Block title={t("strategy.goals")}>
          <ul className="list-disc ps-6 space-y-1 text-base">{s.goals.map((g, i) => <li key={i}>{g}</li>)}</ul>
        </Block>
      )}
      {s.audience && <Block title={t("strategy.audience")}><Box>{s.audience}</Box></Block>}
      {themes.length > 0 && (
        <Block title={t("strategy.themes")}>
          <div className="grid gap-3 sm:grid-cols-3">{themes.map((th, i) => <Box key={i}>{th}</Box>)}</div>
        </Block>
      )}
      {s.postingRhythm && <Block title={t("strategy.rhythm")}><Box>{s.postingRhythm}</Box></Block>}
      {weeks.length > 0 && (
        <Block title={t("strategy.calendar")}>
          <div className="grid gap-3 sm:grid-cols-2">
            {weeks.map((w) => (
              <Box key={w}>
                <div className="font-semibold mb-2">{t("strategy.week", { n: w })}</div>
                <ul className="space-y-3">
                  {s.calendar.filter((c) => c.week === w).map((c, i) => (
                    <li key={i}>
                      <div className="text-sm text-muted-foreground">{[c.day, c.format, c.theme].filter(Boolean).join(" · ")}</div>
                      <div>{c.idea}</div>
                    </li>
                  ))}
                </ul>
              </Box>
            ))}
          </div>
        </Block>
      )}
    </div>
  );
};
