import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { api, ApiError, LimitError, getToken, setToken } from "./api";

const reply = (status: number, body?: unknown) =>
  vi.fn().mockResolvedValue({ status, ok: status < 400, json: async () => body ?? null });

beforeEach(() => {
  const store: Record<string, string> = {};
  vi.stubGlobal("localStorage", {
    getItem: (k: string) => store[k] ?? null,
    setItem: (k: string, v: string) => (store[k] = v),
    removeItem: (k: string) => delete store[k],
  });
  vi.stubGlobal("location", { pathname: "/", assign: vi.fn() });
});
afterEach(() => vi.unstubAllGlobals());

describe("api", () => {
  it("sends the bearer token and JSON, and builds the url", async () => {
    setToken("tok");
    const f = reply(200, { ok: 1 });
    vi.stubGlobal("fetch", f);
    await expect(api.post("team-invite", { a: 1 })).resolves.toEqual({ ok: 1 });
    const [url, init] = f.mock.calls[0];
    expect(String(url)).toBe("http://localhost:8000/api/team-invite");
    expect(init.headers.Authorization).toBe("Bearer tok");
    expect(init.body).toBe('{"a":1}');
  });

  it("puts query values on the url", async () => {
    const f = reply(200, []);
    vi.stubGlobal("fetch", f);
    await api.get("/api/x", { a: 1, b: undefined });
    expect(String(f.mock.calls[0][0])).toBe("http://localhost:8000/api/x?a=1");
  });

  it("maps 409 limit to LimitError and other errors to ApiError with code and status", async () => {
    vi.stubGlobal("fetch", reply(409, { error: "one only", code: "limit" }));
    await expect(api.get("x")).rejects.toBeInstanceOf(LimitError);
    vi.stubGlobal("fetch", reply(403, { error: "no", code: "no_permission" }));
    await expect(api.get("x")).rejects.toMatchObject({ message: "no", code: "no_permission", status: 403 });
    vi.stubGlobal("fetch", reply(422, { message: "bad", errors: { email: ["Enter an email"] } }));
    await expect(api.get("x")).rejects.toBeInstanceOf(ApiError);
    await expect(api.get("x")).rejects.toHaveProperty("message", "Enter an email");
  });

  it("clears the token and goes to /auth on 401", async () => {
    setToken("tok");
    vi.stubGlobal("fetch", reply(401, { message: "Unauthenticated." }));
    await expect(api.get("me")).rejects.toMatchObject({ status: 401 });
    expect(getToken()).toBeNull();
    expect(location.assign).toHaveBeenCalledWith("/auth");
  });

  it("treats 204 as no content", async () => {
    vi.stubGlobal("fetch", reply(204));
    await expect(api.delete("x")).resolves.toBeUndefined();
  });
});
