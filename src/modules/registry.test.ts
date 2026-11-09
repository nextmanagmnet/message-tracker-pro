import { describe, expect, it } from "vitest";
import { areaOfPath, enabledModules } from "./registry";

describe("areaOfPath", () => {
  it("sends /studio and /admin to their own area and everything else to ads", () => {
    expect(areaOfPath("/studio")).toBe("studio");
    expect(areaOfPath("/studio/calendar")).toBe("studio");
    expect(areaOfPath("/admin")).toBe("admin");
    expect(areaOfPath("/admin/modules")).toBe("admin");
    expect(areaOfPath("/campaigns")).toBe("ads");
    expect(areaOfPath("/")).toBe("ads");
    expect(areaOfPath("/studios")).toBe("ads");
  });
});

describe("enabledModules", () => {
  it("falls back to ads when there are no rows", () => {
    expect(enabledModules(null)).toEqual(["ads"]);
    expect(enabledModules([])).toEqual(["ads"]);
  });
  it("hides modules that are off or unknown", () => {
    const rows = [
      { module_id: "ads", status: "off" },
      { module_id: "studio", status: "trial" },
      { module_id: "crm", status: "active" },
    ];
    expect(enabledModules(rows)).toEqual(["studio"]);
  });
});
