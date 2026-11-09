import { Link, useLocation } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { useModules, usePlatformAdmin } from "@/hooks/useModules";
import { ADMIN, MODULES, areaOfPath } from "@/modules/registry";
import { cn } from "@/lib/utils";

/** Switches between the products the customer has (and the admin panel for WOB staff). Hidden when there is only one. */
export const ModuleSwitcher = ({ collapsed }: { collapsed: boolean }) => {
  const { t } = useTranslation();
  const { pathname } = useLocation();
  const { modules } = useModules();
  const { isPlatformAdmin } = usePlatformAdmin();

  const entries = [
    ...modules.map((id) => ({ key: id, to: MODULES[id].home, icon: MODULES[id].icon, label: t(MODULES[id].labelKey) })),
    ...(isPlatformAdmin ? [{ key: "admin", to: ADMIN.home, icon: ADMIN.icon, label: t(ADMIN.labelKey) }] : []),
  ];
  if (entries.length < 2) return null;
  const current = areaOfPath(pathname);

  return (
    <div className={cn("px-3 pt-4 space-y-1", collapsed && "px-3")}>
      {entries.map((e) => (
        <Link
          key={e.key}
          to={e.to}
          title={collapsed ? e.label : undefined}
          className={cn(
            "flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition-colors",
            collapsed && "justify-center px-0",
            current === e.key
              ? "bg-primary/10 text-primary"
              : "text-muted-foreground hover:text-foreground hover:bg-sidebar-accent",
          )}
        >
          <e.icon className="w-4 h-4 shrink-0" />
          {!collapsed && <span className="truncate">{e.label}</span>}
        </Link>
      ))}
    </div>
  );
};
