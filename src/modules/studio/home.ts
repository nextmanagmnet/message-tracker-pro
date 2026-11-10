// Pure logic for the Studio Home dashboard. No React, no Supabase.

export type StepId = "brand" | "strategy" | "publish" | "approved";
export type Step = { id: StepId; done: boolean; to: string };

export type HomeFacts = {
  brandReady: boolean;
  hasStrategy: boolean;
  connectedAccounts: number;
  /** The owner chose "I'll download and post myself" instead of connecting an account. */
  downloadChosen: boolean;
  anyApproved: boolean;
};

/** The setup checklist, in the order the owner should do it. */
export function checklist(f: HomeFacts): Step[] {
  return [
    { id: "brand", done: f.brandReady, to: "/studio/setup" },
    { id: "strategy", done: f.hasStrategy, to: "/studio/setup" },
    { id: "publish", done: f.connectedAccounts > 0 || f.downloadChosen, to: "/studio/accounts" },
    { id: "approved", done: f.anyApproved, to: "/studio/week" },
  ];
}

/** The one thing to do next: the first unfinished step, or null when setup is complete. */
export const nextStep = (steps: Step[]): Step | null => steps.find((s) => !s.done) ?? null;

/** Up to three short theme titles from the strategy (model output: strings or objects). */
export function themeTitles(content: Record<string, unknown> | null | undefined): string[] {
  const raw = content?.themes;
  const items = Array.isArray(raw) ? raw : raw ? [raw] : [];
  return items
    .map((th) => {
      if (typeof th === "string") return th.trim();
      if (th && typeof th === "object") {
        const o = th as Record<string, unknown>;
        const v = [o.name, o.title, o.theme, ...Object.values(o)].find((x) => typeof x === "string" && x.trim());
        return typeof v === "string" ? v.trim() : "";
      }
      return "";
    })
    .filter(Boolean)
    .slice(0, 3);
}
