import { Megaphone, Palette, ShieldCheck, type LucideIcon } from "lucide-react";

/** The products that share one login and one admin panel. Adding a module = one entry here + its routes. */
export type ModuleId = "ads" | "studio";

export interface ModuleInfo {
  id: ModuleId;
  /** i18n key for the name. */
  labelKey: string;
  icon: LucideIcon;
  /** Where the switcher sends the user. */
  home: string;
}

export const MODULES: Record<ModuleId, ModuleInfo> = {
  ads: { id: "ads", labelKey: "modules.ads", icon: Megaphone, home: "/" },
  studio: { id: "studio", labelKey: "modules.studio", icon: Palette, home: "/studio" },
};

export const ADMIN = { labelKey: "modules.admin", icon: ShieldCheck, home: "/admin" };

/** Which area a URL belongs to. Everything that isn't /studio or /admin is the original (ads) product. */
export function areaOfPath(path: string): ModuleId | "admin" {
  if (path === "/admin" || path.startsWith("/admin/")) return "admin";
  if (path === "/studio" || path.startsWith("/studio/")) return "studio";
  return "ads";
}

/** A customer with no module rows yet (before the migration, or a brand-new one) still has the original product. */
export function enabledModules(rows: { module_id: string; status: string }[] | null | undefined): ModuleId[] {
  if (!rows || rows.length === 0) return ["ads"];
  return rows.filter((r) => r.status !== "off" && r.module_id in MODULES).map((r) => r.module_id as ModuleId);
}
