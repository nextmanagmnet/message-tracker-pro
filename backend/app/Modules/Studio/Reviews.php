<?php

namespace App\Modules\Studio;

use App\Modules\Studio\Models\StudioRow;
use Illuminate\Support\Facades\DB;

// Staff review queue (studio_queue_review / studio_review_decide).
class Reviews
{
    /** Queues a pending review (post -> in_review) for reviewed agencies or the deterministic sample. Returns the review id or null. Idempotent. */
    public static function queue(string $postId): ?string
    {
        return DB::transaction(function () use ($postId) {
            $post = DB::table('studio_posts')->where('id', $postId)->lockForUpdate()->first() ?? throw new StudioException('not_found');
            if ($id = DB::table('studio_reviews')->where(['post_id' => $postId, 'status' => 'pending'])->value('id')) {
                return $id;
            }
            $s = DB::table('studio_settings')->where('agency_id', $post->agency_id)->first();
            $pct = $s->review_sample_pct ?? 10;
            if (! ($s->reviewed ?? false) && abs(DB::selectOne('select hashtextextended(?::text, 0) % 100 as h', [$postId])->h) >= $pct) {
                return null;
            }
            $id = StudioRow::t('studio_reviews')->create(['agency_id' => $post->agency_id, 'post_id' => $postId, 'status' => 'pending', 'created_at' => now()])->id;
            DB::table('studio_posts')->where('id', $postId)->update(['status' => 'in_review']);
            Posts::event($postId, $post->agency_id, $post->status, 'in_review', 'queued for staff review', null);
            StudioRow::t('studio_review_audit')->create(['review_id' => $id, 'agency_id' => $post->agency_id, 'post_id' => $postId, 'action' => 'queued', 'created_at' => now()]);

            return $id;
        });
    }

    /** Platform admin decision. Either way the post goes back to the owner as a draft; the note stays on the review. */
    public static function decide(string $reviewId, string $decision, ?string $note, string $actor): void
    {
        $note = trim((string) $note) ?: null;
        if (! in_array($decision, ['approved', 'changes_requested'], true) || ($note !== null && mb_strlen($note) > 2000)) {
            throw new StudioException('bad_request');
        }
        if ($decision === 'changes_requested' && $note === null) {
            throw new StudioException('note_required');
        }
        DB::transaction(function () use ($reviewId, $decision, $note, $actor) {
            $rev = DB::table('studio_reviews')->where('id', $reviewId)->lockForUpdate()->first() ?? throw new StudioException('not_found');
            if ($rev->status !== 'pending') {
                throw new StudioException('already_decided');
            }
            DB::table('studio_reviews')->where('id', $reviewId)->update(['status' => $decision, 'note' => $note, 'reviewer' => $actor, 'decided_at' => now()]);
            DB::table('studio_posts')->where('id', $rev->post_id)->where('status', 'in_review')->update(['status' => 'draft']);
            Posts::event($rev->post_id, $rev->agency_id, 'in_review', 'draft', $decision === 'approved' ? 'review approved' : 'changes requested', $actor);
            StudioRow::t('studio_review_audit')->create(['review_id' => $reviewId, 'agency_id' => $rev->agency_id, 'post_id' => $rev->post_id, 'actor' => $actor, 'action' => $decision, 'note' => $note, 'created_at' => now()]);
        });
    }
}
