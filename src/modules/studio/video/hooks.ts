import { useMutation } from '@tanstack/react-query';
import { runStudioJob } from '@/modules/studio/api';
import type { StoryboardRequest, StoryboardResult } from './types';

/** Plans a video (storyboard only; rendering is not available yet, result has needs_render: true). */
export function usePlanVideo() {
  return useMutation({
    mutationFn: async (req: StoryboardRequest): Promise<StoryboardResult> => {
      return (await runStudioJob<StoryboardResult & Record<string, unknown>>('video', { ...req })) as StoryboardResult;
    },
  });
}
