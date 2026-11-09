import { useMutation } from '@tanstack/react-query';
import { supabase } from '@/integrations/supabase/client';
import type { StoryboardRequest, StoryboardResult } from './types';

/** Plans a video (storyboard only; rendering is not available yet, result has needs_render: true). */
export function usePlanVideo() {
  return useMutation({
    mutationFn: async (req: StoryboardRequest): Promise<StoryboardResult> => {
      const { data, error } = await supabase.functions.invoke('studio-video', { body: req });
      if (error) throw error;
      return data as StoryboardResult;
    },
  });
}
