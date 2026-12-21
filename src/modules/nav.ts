import { BarChart3, CalendarCheck, CalendarDays, ClipboardCheck, CreditCard, Gauge, Images, LayoutDashboard, Link2, Megaphone, Palette, Rocket, Tag, Users, Wand2, type LucideIcon } from "lucide-react";

export type ModuleNavItem = { icon: LucideIcon; key: string; path: string };

// Each module's menu. Add a page = one line here + one route in that module's routes file.
export const studioNav: ModuleNavItem[] = [
  { icon: LayoutDashboard, key: "studio:nav.home", path: "/studio" },
  { icon: CalendarCheck, key: "studio:nav.week", path: "/studio/week" },
  { icon: CalendarDays, key: "studio:nav.calendar", path: "/studio/calendar" },
  { icon: Wand2, key: "studio:nav.create", path: "/studio/create" },
  { icon: Images, key: "studio:nav.library", path: "/studio/library" },
  { icon: Megaphone, key: "studio:nav.campaigns", path: "/studio/campaigns" },
  { icon: BarChart3, key: "studio:nav.results", path: "/studio/results" },
  { icon: Palette, key: "studio:nav.brand", path: "/studio/brand" },
  { icon: Link2, key: "studio:nav.accounts", path: "/studio/accounts" },
  { icon: CreditCard, key: "studio:nav.plan", path: "/studio/plan" },
  { icon: Rocket, key: "studio:nav.setup", path: "/studio/setup" },
];

export const adminNav: ModuleNavItem[] = [
  { icon: Users, key: "admin:nav.customers", path: "/admin" },
  { icon: Tag, key: "admin:nav.plans", path: "/admin/plans" },
  { icon: ClipboardCheck, key: "admin:nav.review", path: "/admin/review" },
  { icon: Gauge, key: "admin:nav.usage", path: "/admin/usage" },
];

