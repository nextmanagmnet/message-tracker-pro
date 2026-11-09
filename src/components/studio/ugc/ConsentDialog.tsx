import { useState } from "react";
import { useTranslation } from "react-i18next";
import { Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { MAX_PHOTOS, RELATIONS, type Relation } from "@/modules/studio/ugc/consent";

export type ConsentForm = { subjectName: string; relation: Relation; photos: File[] };

/** Collects who the person is, their photos and a required tick. The parent saves it (see createConsent). */
export function ConsentDialog({ open, onOpenChange, onSubmit, busy }: {
  open: boolean;
  onOpenChange: (o: boolean) => void;
  onSubmit: (f: ConsentForm) => void;
  busy?: boolean;
}) {
  const { t } = useTranslation("studioUgc");
  const [name, setName] = useState("");
  const [relation, setRelation] = useState<Relation>("owner");
  const [photos, setPhotos] = useState<File[]>([]);
  const [ticked, setTicked] = useState(false);
  const ok = name.trim().length > 0 && ticked && !busy;
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-lg">
        <DialogHeader>
          <DialogTitle>{t("consentTitle")}</DialogTitle>
          <DialogDescription>{t("consentIntro")}</DialogDescription>
        </DialogHeader>
        <div className="space-y-4">
          <div className="space-y-2">
            <Label htmlFor="ugc-name">{t("subjectName")}</Label>
            <Input id="ugc-name" value={name} maxLength={200} onChange={(e) => setName(e.target.value)} />
          </div>
          <fieldset className="space-y-2">
            <legend className="text-sm font-medium">{t("relation")}</legend>
            <div className="flex flex-wrap gap-2">
              {RELATIONS.map((r) => (
                <button key={r} type="button" aria-pressed={relation === r} onClick={() => setRelation(r)}
                  className={`px-4 py-2 rounded-full border text-sm ${relation === r ? "bg-primary text-primary-foreground border-primary" : "bg-background border-border"}`}>
                  {t(`relations.${r}`)}
                </button>
              ))}
            </div>
          </fieldset>
          <div className="space-y-2">
            <Label htmlFor="ugc-photos">{t("photos", { max: MAX_PHOTOS })}</Label>
            <Input id="ugc-photos" type="file" accept="image/png,image/jpeg,image/webp" multiple
              onChange={(e) => setPhotos(Array.from(e.target.files ?? []).slice(0, MAX_PHOTOS))} />
          </div>
          <div className="rounded-md border bg-muted/40 p-3 text-sm space-y-2">
            <p className="font-medium">{t("draftBadge")}</p>
            <p>{t("consentText")}</p>
          </div>
          <div className="flex items-start gap-3">
            <Checkbox id="ugc-tick" checked={ticked} onCheckedChange={(v) => setTicked(v === true)} />
            <Label htmlFor="ugc-tick" className="leading-snug">{t("tick")}</Label>
          </div>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>{t("cancel")}</Button>
          <Button disabled={!ok} onClick={() => onSubmit({ subjectName: name, relation, photos })}>
            {busy && <Loader2 className="h-4 w-4 animate-spin me-2" />}
            {t("sign")}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
