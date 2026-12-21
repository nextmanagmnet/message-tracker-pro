import { useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { UserPlus } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Chip } from "@/components/studio/StudioBits";
import { CharacterPicker } from "@/components/studio/ugc/CharacterPicker";
import { ConsentDialog, type ConsentForm } from "@/components/studio/ugc/ConsentDialog";
import { useAuth } from "@/hooks/useAuth";
import { createCharacter, createConsent } from "@/modules/studio/ugc/consent";
import { DIALECTS, DURATION, clampSec, type Dialect } from "@/modules/studio/create";

type Props = {
  agencyId: string;
  type: "video" | "ugc";
  durationSec: number; setDurationSec: (n: number) => void;
  dialect: Dialect; setDialect: (d: Dialect) => void;
  characterId: string | null; setCharacterId: (id: string | null) => void;
};

/** Extra inputs for video (length) and person video (length, dialect, presenter). */
export const MotionFields = (p: Props) => {
  const { t } = useTranslation("studioCreate");
  const { user } = useAuth();
  const qc = useQueryClient();
  const [consentOpen, setConsentOpen] = useState(false);
  const [saving, setSaving] = useState(false);
  const { min, max } = DURATION[p.type];
  const sec = clampSec(p.type, p.durationSec);

  const savePerson = async (f: ConsentForm) => {
    if (!user) return;
    setSaving(true);
    try {
      const { consent, assetIds } = await createConsent({ agencyId: p.agencyId, userId: user.id, ...f });
      const ch = await createCharacter({ agencyId: p.agencyId, name: f.subjectName, consentId: consent.id, referenceAssetIds: assetIds });
      await qc.invalidateQueries({ queryKey: ["studio-characters", p.agencyId] });
      p.setCharacterId(ch.id);
      setConsentOpen(false);
      toast.success(t("personSaved"));
    } catch {
      toast.error(t("personFailed"));
    } finally {
      setSaving(false);
    }
  };

  return (
    <>
      <section className="space-y-3">
        <label htmlFor="create-duration" className="text-xl font-semibold block">{t("durationLabel")}</label>
        <div className="flex items-center gap-4">
          <input id="create-duration" type="range" min={min} max={max} step={1} value={sec}
            onChange={(e) => p.setDurationSec(Number(e.target.value))} className="flex-1 accent-primary" />
          <span className="text-lg tabular-nums min-w-[5rem] text-end">{t("durationValue", { n: sec })}</span>
        </div>
      </section>

      {p.type === "ugc" && (
        <>
          <section className="space-y-3">
            <h2 className="text-xl font-semibold">{t("dialectLabel")}</h2>
            <div className="flex flex-wrap gap-2">
              {DIALECTS.map((d) => <Chip key={d} active={p.dialect === d} onClick={() => p.setDialect(d)}>{t(`dialects.${d}`)}</Chip>)}
            </div>
          </section>
          <section className="space-y-3">
            <h2 className="text-xl font-semibold">{t("presenterLabel")}</h2>
            <CharacterPicker agencyId={p.agencyId} value={p.characterId} onChange={p.setCharacterId} />
            <Button type="button" variant="outline" size="lg" className="h-12 gap-2" disabled={!user} onClick={() => setConsentOpen(true)}>
              <UserPlus className="w-5 h-5" />{t("addPerson")}
            </Button>
            <ConsentDialog open={consentOpen} onOpenChange={setConsentOpen} onSubmit={(f) => void savePerson(f)} busy={saving} />
          </section>
        </>
      )}
    </>
  );
};
