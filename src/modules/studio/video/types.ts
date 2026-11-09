// Frontend mirror of supabase/functions/_shared/studio/video.ts (src cannot import from supabase/).
export type Transition = 'cut' | 'fade' | 'slide' | 'zoom';

export interface Scene {
  durationSec: number;
  visualPrompt: string;
  textLines: string[];
  voiceover: string;
  transition: Transition;
}
export interface Storyboard {
  title: string;
  scenes: Scene[];
  totalSec: number;
}
export interface StoryboardResult {
  jobId: string;
  storyboard: Storyboard;
  needs_render: boolean;
}
export interface StoryboardRequest {
  agencyId: string;
  brandId: string;
  brief: string;
  durationSec: number;
  quality: 'fast' | 'best';
  language?: 'ar' | 'en';
}
