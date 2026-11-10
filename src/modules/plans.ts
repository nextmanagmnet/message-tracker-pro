/** Lowercase ascii slug; non-latin names (e.g. Arabic) fall back to "plan". */
export const slugify = (s: string): string =>
  s
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "") || "plan";

/** Plan id = `<module>-<slug of name>`, with -2, -3… appended if already taken. */
export const makePlanId = (moduleId: string, name: string, existing: string[]): string => {
  const base = `${moduleId}-${slugify(name)}`;
  let id = base;
  for (let n = 2; existing.includes(id); n++) id = `${base}-${n}`;
  return id;
};

/** Parses a USD price typed by the admin; null if empty, negative, not a number or over the DB limit (numeric(10,2)). */
export const parsePrice = (input: string): number | null => {
  const s = input.trim();
  if (!/^\d+(\.\d{1,2})?$/.test(s)) return null;
  const n = Number(s);
  return n < 100_000_000 ? n : null;
};

/** Parses the monthly credits typed by the admin: a whole number 0..2147483647 (Postgres int); empty = 0. */
export const parseCredits = (input: string): number | null => {
  const s = input.trim();
  if (s === "") return 0;
  if (!/^\d+$/.test(s)) return null;
  const n = Number(s);
  return n <= 2_147_483_647 ? n : null;
};

export const formatPrice = (n: number): string =>
  new Intl.NumberFormat("en-US", { style: "currency", currency: "USD" }).format(n);
