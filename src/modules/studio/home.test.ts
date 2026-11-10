import { describe, expect, it } from "vitest";
import { checklist, nextStep, themeTitles, type HomeFacts } from "./home";

const none: HomeFacts = { brandReady: false, hasStrategy: false, connectedAccounts: 0, downloadChosen: false, anyApproved: false };

describe("checklist / nextStep", () => {
  it("starts with the brand", () => {
    expect(nextStep(checklist(none))?.id).toBe("brand");
  });
  it("walks the steps in order", () => {
    expect(nextStep(checklist({ ...none, brandReady: true }))?.id).toBe("strategy");
    expect(nextStep(checklist({ ...none, brandReady: true, hasStrategy: true }))).toMatchObject({ id: "publish", to: "/studio/accounts" });
  });
  it("counts a connected account or the download choice as the publish step", () => {
    const base = { ...none, brandReady: true, hasStrategy: true };
    expect(nextStep(checklist({ ...base, connectedAccounts: 1 }))?.id).toBe("approved");
    expect(nextStep(checklist({ ...base, downloadChosen: true }))?.id).toBe("approved");
  });
  it("returns null when everything is done", () => {
    expect(nextStep(checklist({ brandReady: true, hasStrategy: true, connectedAccounts: 0, downloadChosen: true, anyApproved: true }))).toBeNull();
  });
  it("still points at the earliest gap", () => {
    expect(nextStep(checklist({ ...none, hasStrategy: true, anyApproved: true }))?.id).toBe("brand");
  });
});

describe("themeTitles", () => {
  it("reads strings and objects, max three", () => {
    expect(themeTitles({ themes: ["a", { name: "b", idea: "x" }, { idea: "c" }, "d"] })).toEqual(["a", "b", "c"]);
  });
  it("is forgiving", () => {
    expect(themeTitles(null)).toEqual([]);
    expect(themeTitles({ themes: "one" })).toEqual(["one"]);
    expect(themeTitles({ themes: [null, 3, " ", {}] })).toEqual([]);
  });
});
