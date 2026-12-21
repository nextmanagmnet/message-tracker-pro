<?php

namespace App\Modules\Studio;

use App\Modules\Studio\Models\StudioRow;
use Illuminate\Support\Facades\DB;

// Everything that changes a post or its audit trail (studio_set_post_status, studio_save_asset, studio_add_post_from_asset,
// studio_set_post_assets and the 'created' event trigger). Callers check Access first.
class Posts
{
    public const STATUSES = ['draft', 'in_review', 'approved', 'skipped', 'scheduled', 'posted', 'failed'];

    private const MEMBER_MOVES = ['draft' => ['approved', 'skipped'], 'approved' => ['draft', 'skipped'], 'skipped' => ['draft']];

    public const EDITABLE = ['caption', 'hashtags', 'headline', 'cta', 'scheduled_for'];

    public static function event(string $post, string $agency, ?string $from, string $to, ?string $note, ?string $actor): void
    {
        StudioRow::t('studio_post_events')->create(['post_id' => $post, 'agency_id' => $agency, 'from_status' => $from, 'to_status' => $to,
            'note' => $note !== null ? mb_substr($note, 0, 1000) : null, 'actor' => $actor, 'created_at' => now()]);
    }

    public static function create(array $attrs, ?string $actor): StudioRow
    {
        return DB::transaction(function () use ($attrs, $actor) {
            $post = StudioRow::t('studio_posts')->create($attrs + ['status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);
            self::event($post->id, $post->agency_id, null, $post->status, 'created', $actor);

            return $post->refresh();
        });
    }

    /** $privileged = platform admin or the system (queue, cron, WhatsApp): any move; members only the MEMBER_MOVES. */
    public static function setStatus(string $postId, string $status, ?string $note, ?string $actor, bool $privileged): string
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new StudioException('bad_request');
        }

        return DB::transaction(function () use ($postId, $status, $note, $actor, $privileged) {
            $post = DB::table('studio_posts')->where('id', $postId)->lockForUpdate()->first() ?? throw new StudioException('not_found');
            if ($post->status === $status) {
                return $status;
            }
            if (! $privileged && ! in_array($status, self::MEMBER_MOVES[$post->status] ?? [], true)) {
                throw new StudioException('bad_transition');
            }
            DB::table('studio_posts')->where('id', $postId)->update(['status' => $status]);
            self::event($postId, $post->agency_id, $post->status, $status, $note, $actor);

            return $status;
        });
    }

    /** Edit text fields; only while the post has not been handed on. */
    public static function edit(string $postId, array $changes): StudioRow
    {
        $post = StudioRow::t('studio_posts')->findOrFail($postId);
        if (! in_array($post->status, ['draft', 'approved', 'skipped'], true)) {
            throw new StudioException('bad_transition');
        }
        $post->update(array_intersect_key($changes, array_flip(self::EDITABLE)));

        return $post->refresh();
    }

    public static function saveAsset(string $agency, mixed $path, mixed $kind, mixed $meta): StudioRow
    {
        if (! is_string($path) || strlen($path) > 500 || ! str_starts_with($path, "$agency/") || strlen($path) <= strlen($agency) + 1 || str_contains($path, '..')
            || ! in_array($kind, ['image', 'carousel', 'video', 'ugc'], true) || ($meta !== null && (! is_array($meta) || strlen(json_encode($meta)) > 51200))) {
            throw new StudioException('bad_request');
        }

        return StudioRow::t('studio_assets')->create(['agency_id' => $agency, 'kind' => $kind, 'storage_path' => $path, 'meta' => $meta ?: new \stdClass, 'approved' => false, 'created_at' => now()]);
    }

    public static function addFromAsset(string $agency, string $brand, string $asset, mixed $format, string $caption, string $headline, string $cta, string $weekStart): StudioRow
    {
        if (! in_array($format, ['image', 'carousel', 'video', 'ugc', 'story'], true) || mb_strlen($caption) > 5000 || mb_strlen($headline) > 300 || mb_strlen($cta) > 300) {
            throw new StudioException('bad_request');
        }
        if (! DB::table('studio_brands')->where(['id' => $brand, 'agency_id' => $agency])->exists() || ! DB::table('studio_assets')->where(['id' => $asset, 'agency_id' => $agency])->exists()) {
            throw new StudioException('not_found');
        }

        return self::create(['agency_id' => $agency, 'brand_id' => $brand, 'week_start' => $weekStart, 'format' => $format, 'caption' => $caption,
            'headline' => $headline, 'cta' => $cta, 'asset_ids' => [$asset], 'ai_generated' => true], null);
    }

    public static function setAssets(string $postId, array $ids): void
    {
        DB::transaction(function () use ($postId, $ids) {
            $post = DB::table('studio_posts')->where('id', $postId)->lockForUpdate()->first() ?? throw new StudioException('not_found');
            if (! in_array($post->status, ['draft', 'approved', 'skipped'], true)) {
                throw new StudioException('bad_transition');
            }
            $ids = array_values($ids);
            if (count($ids) > 10 || count($ids) !== count(array_unique($ids)) || array_filter($ids, fn ($i) => ! is_string($i))) {
                throw new StudioException('bad_request');
            }
            if (DB::table('studio_assets')->whereIn('id', $ids)->where('agency_id', $post->agency_id)->count() !== count($ids)) {
                throw new StudioException('not_found');
            }
            DB::table('studio_posts')->where('id', $postId)->update(['asset_ids' => json_encode($ids)]);
        });
    }
}
