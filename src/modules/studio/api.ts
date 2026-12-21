// Thin client for the Laravel Studio API (backend/app/Modules/Studio). Replaces supabase.from/.rpc/.storage/.functions.
import { useCallback, useEffect, useRef, useState } from "react";
import { api, ApiError } from "@/lib/api";

const base = (agencyId: string) => `studio/${agencyId}`;

/** GET /studio/{agency}/{resource}, e.g. list("a1","posts",{from,to}). */
export const list = <T>(agencyId: string, resource: string, query?: Record<string, string | number | boolean | null | undefined>) =>
  api.get<T[]>(`${base(agencyId)}/${resource}`, query);

export const one = async <T>(agencyId: string, resource: string, query?: Record<string, string | number | boolean | null | undefined>) =>
  (await list<T>(agencyId, resource, { ...query, limit: 1 }))[0] ?? null;

export const balance = (agencyId: string) =>
  api.get<{ balance: number; costs: { kind: string; quality: string; credits: number }[] }>(`${base(agencyId)}/balance`);

/** Time-limited URL for an image/video tag (those cannot send a Bearer header). */
export async function signStudioPath(path: string, download?: string): Promise<string | null> {
  try {
    return (await api.post<{ url: string }>("studio/signed-url", { path, download })).url;
  } catch {
    return null;
  }
}

/** Uploads under the agency's folder; returns the storage path. */
const EXT: Record<string, string> = { "image/png": "png", "image/jpeg": "jpg", "image/webp": "webp", "application/pdf": "pdf" };
export async function uploadStudioFile(agencyId: string, file: Blob): Promise<string> {
  // the server picks the type from the file name, so a bare Blob gets one from its mime type
  const named = file instanceof File && file.name.includes(".") ? file : new File([file], `upload.${EXT[file.type] ?? "bin"}`, { type: file.type });
  return (await api.upload<{ path: string }>(`${base(agencyId)}/files`, named)).path;
}

export type StudioJob = {
  id: string; agency_id: string; kind: string; status: "queued" | "running" | "done" | "failed";
  output: Record<string, unknown> | null; error: string | null;
};

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
const POLL_MS = 1500;
const TIMEOUT_MS = 10 * 60 * 1000;

/** Polls GET /studio/{agency}/jobs?id= until the job is done (returns it) or failed (throws ApiError). */
export async function waitForJob(agencyId: string, jobId: string, opts: { intervalMs?: number; timeoutMs?: number } = {}): Promise<StudioJob> {
  const every = opts.intervalMs ?? POLL_MS;
  const until = Date.now() + (opts.timeoutMs ?? TIMEOUT_MS);
  for (;;) {
    const job = await one<StudioJob>(agencyId, "jobs", { id: jobId });
    if (job?.status === "done") return job;
    if (job?.status === "failed") throw new ApiError(job.error ?? "Generation failed", "job_failed");
    if (Date.now() > until) throw new ApiError("Generation took too long", "timeout");
    await sleep(every);
  }
}

/**
 * POST a generation endpoint (generate | strategy | week | video | ugc | brand-ai), then wait for its job.
 * Resolves to {jobId, ...job.output}. A synchronous answer without jobId (week with existing posts) is returned as is.
 */
export async function runStudioJob<T extends Record<string, unknown> = Record<string, unknown>>(
  endpoint: string, body: { agencyId: string } & Record<string, unknown>, opts?: { intervalMs?: number; timeoutMs?: number },
): Promise<T & { jobId?: string }> {
  const res = await api.post<{ jobId?: string } & Record<string, unknown>>(`studio/${endpoint}`, body);
  if (!res.jobId) return res as T;
  const job = await waitForJob(body.agencyId, res.jobId, opts);
  return { jobId: job.id, ...(job.output ?? {}) } as T & { jobId: string };
}

export type StudioAsset = { id: string; kind: string; storage_path: string; meta: Record<string, unknown> | null; approved: boolean; created_at: string; job_id: string | null };

/** Image/carousel generation: the job's assets come back as `assets`, like the old edge function. */
export async function generateAssets(body: { agencyId: string } & Record<string, unknown>) {
  const out = await runStudioJob(`generate`, body);
  const assets = out.jobId ? await list<StudioAsset>(body.agencyId, "assets", { job_id: out.jobId }) : [];
  return { ...out, assets };
}

export type JobState = "idle" | "running" | "done" | "failed";

/**
 * Hook form of runStudioJob for screens that show progress: `state` is idle -> running -> done|failed.
 * `run` resolves to the result (or null on failure; `error` holds the ApiError).
 */
export function useStudioJob<T extends Record<string, unknown> = Record<string, unknown>>(endpoint: string) {
  const [state, setState] = useState<JobState>("idle");
  const [error, setError] = useState<ApiError | null>(null);
  const live = useRef(true);
  useEffect(() => () => { live.current = false; }, []);
  const run = useCallback(async (body: { agencyId: string } & Record<string, unknown>) => {
    setState("running");
    setError(null);
    try {
      const out = await runStudioJob<T>(endpoint, body);
      if (live.current) setState("done");
      return out;
    } catch (e) {
      if (live.current) { setError(e as ApiError); setState("failed"); }
      return null;
    }
  }, [endpoint]);
  return { run, state, error, busy: state === "running" };
}
