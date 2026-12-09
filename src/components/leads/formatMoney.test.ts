import { describe, expect, it, vi } from "vitest";
import { formatMoney } from "./shared";

// shared.ts imports the Supabase client, which needs env settings the test does not have.
vi.mock("@/integrations/supabase/client", () => ({ supabase: {} }));

describe("formatMoney", () => {
  it("does not crash on a missing, empty or invalid currency", () => {
    expect(formatMoney("en-US", 5, null)).toBe("$5.00");
    expect(formatMoney("en-US", 5, "")).toBe("$5.00");
    expect(formatMoney("en-US", 5, undefined)).toBe("$5.00");
    expect(formatMoney("en-US", 5, "NOT-A-CODE")).toBe("$5.00");
  });
  it("keeps a real currency and the dash for no number", () => {
    expect(formatMoney("en-US", 5, "EUR")).toContain("€");
    expect(formatMoney("en-US", null, "USD")).toBe("—");
    expect(formatMoney("en-US", NaN, "USD")).toBe("—");
  });
});
