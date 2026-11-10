// Maps a studio_reserve_credits RPC failure (RAISE EXCEPTION 'STUDIO_*') to an HTTP status + body.
// Pure: no Deno APIs, so vitest can import it.
const MAP: [string, number, string, string][] = [
  ["STUDIO_NO_CREDITS", 402, "no_credits", "Not enough credits"],
  ["STUDIO_DAILY_CAP", 429, "daily_cap", "Daily credit limit reached. Try again tomorrow."],
  ["STUDIO_FORBIDDEN", 403, "forbidden", "Access denied"],
  ["STUDIO_BAD_REQUEST", 400, "bad_request", "Invalid request"],
];

export function reserveError(err: { message?: string } | null | undefined): { status: number; body: { error: string; code: string } } {
  const msg = err?.message ?? "";
  const hit = MAP.find(([key]) => msg.includes(key));
  if (hit) return { status: hit[1], body: { error: hit[3], code: hit[2] } };
  return { status: 500, body: { error: "Something went wrong. Try again.", code: "error" } };
}

export function reserveErrorResponse(err: { message?: string } | null | undefined, headers: HeadersInit = {}): Response {
  const { status, body } = reserveError(err);
  return new Response(JSON.stringify(body), { status, headers: { ...headers, "Content-Type": "application/json" } });
}
