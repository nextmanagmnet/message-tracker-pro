import { describe, expect, it } from "vitest";
import { reserveError, reserveErrorResponse } from "./errors";

describe("reserveError", () => {
  it.each([
    ["STUDIO_NO_CREDITS", 402, "no_credits"],
    ["STUDIO_DAILY_CAP", 429, "daily_cap"],
    ["STUDIO_FORBIDDEN", 403, "forbidden"],
    ["STUDIO_BAD_REQUEST", 400, "bad_request"],
  ])("maps %s", (message, status, code) => {
    const r = reserveError({ message });
    expect(r.status).toBe(status);
    expect(r.body.code).toBe(code);
  });

  it("falls back to a generic 500 without leaking the message", () => {
    for (const err of [null, undefined, {}, { message: "connection reset: secret detail" }]) {
      const r = reserveError(err);
      expect(r.status).toBe(500);
      expect(r.body.error).not.toContain("secret");
    }
  });

  it("builds a JSON Response", async () => {
    const res = reserveErrorResponse({ message: "STUDIO_DAILY_CAP" }, { "X-Test": "1" });
    expect(res.status).toBe(429);
    expect(res.headers.get("X-Test")).toBe("1");
    expect(await res.json()).toMatchObject({ code: "daily_cap" });
  });
});
