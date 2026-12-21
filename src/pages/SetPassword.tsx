import { useState } from "react";
import { useNavigate, useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Logo } from "@/components/brand/Logo";
import { useAuth, type SessionPayload } from "@/hooks/useAuth";
import { api } from "@/lib/api";

// /accept-invite?token=&email= (a team or client invite) and /reset-password?token=&email= (forgot password):
// both are "choose a password with a one-time link". An invite also signs the person in.
export default function SetPassword({ kind }: { kind: "invite" | "reset" }) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const { adopt } = useAuth();
  const [params] = useSearchParams();
  const token = params.get("token") ?? "";
  const email = params.get("email") ?? "";
  const [password, setPassword] = useState("");
  const [confirm, setConfirm] = useState("");
  const [busy, setBusy] = useState(false);

  const save = async () => {
    if (password.length < 8) return toast.error(t("auth.passwordTooShort"));
    if (password !== confirm) return toast.error(t("auth.passwordMismatch"));
    setBusy(true);
    try {
      if (kind === "invite") {
        adopt(await api.post<SessionPayload>("auth/accept-invite", { email, token, password }));
        navigate("/", { replace: true });
      } else {
        await api.post("auth/reset-password", { email, token, password });
        toast.success(t("auth.passwordSaved"));
        navigate("/auth", { replace: true });
      }
    } catch (e) {
      toast.error(e instanceof Error ? e.message : t("auth.failed"));
    } finally {
      setBusy(false);
    }
  };

  const valid = !!token && !!email;
  return (
    <div className="min-h-screen flex items-center justify-center bg-background wob-mesh-hero p-4">
      <div className="glass-card w-full max-w-md space-y-4 p-8">
        <Logo variant="horizontal" className="h-10" />
        <h1 className="text-xl font-semibold text-foreground">
          {kind === "invite" ? t("auth.invitePageTitle") : t("auth.resetPageTitle")}
        </h1>
        {valid ? (
          <>
            <p className="text-sm text-muted-foreground">{t("auth.setPasswordHint", { email })}</p>
            <div className="space-y-1.5">
              <Label htmlFor="pw">{t("auth.newPassword")}</Label>
              <Input
                id="pw"
                type="password"
                autoComplete="new-password"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
              />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="pw2">{t("auth.confirmPassword")}</Label>
              <Input
                id="pw2"
                type="password"
                autoComplete="new-password"
                value={confirm}
                onChange={(e) => setConfirm(e.target.value)}
                onKeyDown={(e) => e.key === "Enter" && !busy && save()}
              />
            </div>
            <Button variant="glow" className="w-full" onClick={save} disabled={busy}>
              {busy && <Loader2 className="h-4 w-4 animate-spin" />} {t("auth.savePassword")}
            </Button>
          </>
        ) : (
          <p className="text-sm text-destructive">{t("auth.linkInvalid")}</p>
        )}
      </div>
    </div>
  );
}
