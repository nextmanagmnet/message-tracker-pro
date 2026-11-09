import { LayoutDashboard, Palette, Rocket, Tag, Users, type LucideIcon } from "lucide-react";

export type ModuleNavItem = { icon: LucideIcon; key: string; path: string };

// Each module's menu. Add a page = one line here + one route in that module's routes file.
export const studioNav: ModuleNavItem[] = [
  { icon: LayoutDashboard, key: "studio:nav.home", path: "/studio" },
  { icon: Rocket, key: "studio:nav.setup", path: "/studio/setup" },
  { icon: Palette, key: "studio:nav.brand", path: "/studio/brand" },
];

export const adminNav: ModuleNavItem[] = [
  { icon: Users, key: "admin:nav.customers", path: "/admin" },
  { icon: Tag, key: "admin:nav.plans", path: "/admin/plans" },
];

