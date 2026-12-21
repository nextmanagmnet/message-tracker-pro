// The one HTTP client for the Laravel backend. Bearer token in localStorage, JSON in and out.
// 401 clears the token and sends the user to /auth. Errors are ApiError (.status, .code).
export const API_URL: string = (import.meta.env.VITE_API_URL ?? "http://localhost:8000").replace(/\/+$/, "");
const TOKEN_KEY = "wob_token";

export const getToken = () => localStorage.getItem(TOKEN_KEY);
export const setToken = (t: string | null) => (t ? localStorage.setItem(TOKEN_KEY, t) : localStorage.removeItem(TOKEN_KEY));

/** Server errors keep their machine-readable code (insufficient_funds, limit, no_permission, ...) next to the message. */
export class ApiError extends Error {
  constructor(
    message: string,
    readonly code?: string,
    readonly status?: number,
  ) {
    super(message);
  }
}

/** 409 {code:'limit'}: the plan limit of an individual account. */
export class LimitError extends ApiError {
  constructor(message: string) {
    super(message, "limit", 409);
  }
}

type Query = Record<string, string | number | boolean | null | undefined>;

async function request<T>(method: string, path: string, body?: unknown, query?: Query): Promise<T> {
  const url = new URL(`${API_URL}/api/${path.replace(/^\/+(api\/)?/, "")}`);
  for (const [k, v] of Object.entries(query ?? {})) if (v !== undefined && v !== null) url.searchParams.set(k, String(v));
  const headers: Record<string, string> = { Accept: "application/json" };
  const token = getToken();
  if (token) headers.Authorization = `Bearer ${token}`;
  let payload: BodyInit | undefined;
  if (body instanceof FormData) payload = body;
  else if (body !== undefined) {
    headers["Content-Type"] = "application/json";
    payload = JSON.stringify(body);
  }

  let res: Response;
  try {
    res = await fetch(url, { method, headers, body: payload });
  } catch {
    throw new ApiError("Could not reach the server", "network");
  }
  if (res.status === 204) return undefined as T;
  const data = await res.json().catch(() => null);
  if (res.status === 401 && token) {
    setToken(null);
    if (!location.pathname.startsWith("/auth")) location.assign("/auth");
  }
  if (!res.ok) {
    // Laravel validation errors: {message, errors:{field:[..]}}
    const first = data?.errors ? (Object.values(data.errors)[0] as string[] | undefined)?.[0] : undefined;
    const message = data?.error ?? first ?? data?.message ?? `Request failed (${res.status})`;
    if (res.status === 409 && data?.code === "limit") throw new LimitError(message);
    throw new ApiError(message, data?.code, res.status);
  }
  return data as T;
}

export const api = {
  get: <T = unknown>(path: string, query?: Query) => request<T>("GET", path, undefined, query),
  post: <T = unknown>(path: string, body?: unknown) => request<T>("POST", path, body ?? {}),
  put: <T = unknown>(path: string, body?: unknown) => request<T>("PUT", path, body ?? {}),
  patch: <T = unknown>(path: string, body?: unknown) => request<T>("PATCH", path, body ?? {}),
  delete: <T = unknown>(path: string) => request<T>("DELETE", path),
  /** multipart/form-data POST; pass a File/Blob under any field name, e.g. api.upload("x/upload", file, "file", {a: "1"}). */
  upload: <T = unknown>(path: string, file: Blob, field = "file", extra: Record<string, string> = {}) => {
    const fd = new FormData();
    for (const [k, v] of Object.entries(extra)) fd.append(k, v);
    fd.append(field, file);
    return request<T>("POST", path, fd);
  },
};
