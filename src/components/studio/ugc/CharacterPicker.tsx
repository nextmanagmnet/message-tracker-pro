import { useQuery } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import { list } from "@/modules/studio/api";
import { cn } from "@/lib/utils";
import { isLive, type Character, type Consent } from "@/modules/studio/ugc/consent";

/** Lists the agency's saved characters. Characters whose consent was revoked are shown but cannot be picked. */
export function CharacterPicker({ agencyId, value, onChange }: {
  agencyId: string;
  value: string | null;
  onChange: (id: string | null) => void;
}) {
  const { t } = useTranslation("studioUgc");
  const q = useQuery({
    queryKey: ["studio-characters", agencyId],
    queryFn: async () => {
      const [c, k] = await Promise.all([list<Character>(agencyId, "characters"), list<Consent>(agencyId, "consents")]);
      const consents = new Map(k.map((x) => [x.id, x]));
      return c.map((ch) => ({ ch, live: isLive(consents.get(ch.consent_id)) }));
    },
  });
  if (q.isError) return <p className="text-sm text-muted-foreground">{t("loadFailed")}</p>;
  const rows = q.data ?? [];
  return (
    <div className="space-y-2" role="radiogroup" aria-label={t("pickerLabel")}>
      <button type="button" role="radio" aria-checked={value === null} onClick={() => onChange(null)}
        className={cn("w-full text-start px-4 py-3 rounded-lg border", value === null ? "border-primary bg-primary/5" : "border-border")}>
        {t("noCharacter")}
      </button>
      {rows.map(({ ch, live }) => (
        <button key={ch.id} type="button" role="radio" aria-checked={value === ch.id} disabled={!live}
          onClick={() => onChange(ch.id)}
          className={cn("w-full text-start px-4 py-3 rounded-lg border disabled:opacity-50",
            value === ch.id ? "border-primary bg-primary/5" : "border-border")}>
          <span className="font-medium">{ch.name}</span>
          {!live && <span className="ms-2 text-sm text-destructive">{t("revoked")}</span>}
        </button>
      ))}
      {!q.isLoading && rows.length === 0 && <p className="text-sm text-muted-foreground">{t("noCharacters")}</p>}
    </div>
  );
}
