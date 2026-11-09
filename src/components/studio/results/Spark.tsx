import { sparkPoints } from "@/modules/studio/results";

/** Tiny trend line, drawn by hand. `label` is read by screen readers. */
export const Spark = ({ values, label }: { values: number[]; label: string }) => (
  <svg viewBox="0 0 160 40" className="w-full h-16 text-primary" role="img" aria-label={label} preserveAspectRatio="none">
    <polyline points={sparkPoints(values)} fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" vectorEffect="non-scaling-stroke" />
    {values.length === 1 && <circle cx="80" cy="20" r="3" fill="currentColor" />}
  </svg>
);
