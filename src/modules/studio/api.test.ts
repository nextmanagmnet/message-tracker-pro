import { beforeEach, describe, expect, it, vi } from "vitest";

const get = vi.fn();
const post = vi.fn();
vi.mock("@/lib/api", () => ({
  api: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a) },
  ApiError: class extends Error { constructor(m: string, readonly code?: string) { super(m); } },
}));

import { runStudioJob, waitForJob } from "./api";

beforeEach(() => { get.mockReset(); post.mockReset(); });

describe("studio jobs", () => {
  it("polls until done and merges the output", async () => {
    post.mockResolvedValue({ jobId: "j1", status: "queued" });
    get.mockResolvedValueOnce([{ id: "j1", status: "running" }]).mockResolvedValueOnce([{ id: "j1", status: "done", output: { strategyId: "s1" } }]);
    await expect(runStudioJob("strategy", { agencyId: "a" }, { intervalMs: 1 })).resolves.toEqual({ jobId: "j1", strategyId: "s1" });
    expect(post).toHaveBeenCalledWith("studio/strategy", { agencyId: "a" });
    expect(get).toHaveBeenCalledWith("studio/a/jobs", { id: "j1", limit: 1 });
  });
  it("throws the job error when it failed", async () => {
    get.mockResolvedValue([{ id: "j", status: "failed", error: "boom" }]);
    await expect(waitForJob("a", "j", { intervalMs: 1 })).rejects.toThrow("boom");
  });
  it("returns a synchronous answer as is (week with existing posts)", async () => {
    post.mockResolvedValue({ posts: [], existing: true });
    await expect(runStudioJob("week", { agencyId: "a" })).resolves.toEqual({ posts: [], existing: true });
    expect(get).not.toHaveBeenCalled();
  });
  it("times out", async () => {
    get.mockResolvedValue([{ id: "j", status: "queued" }]);
    await expect(waitForJob("a", "j", { intervalMs: 1, timeoutMs: 5 })).rejects.toThrow("too long");
  });
});
