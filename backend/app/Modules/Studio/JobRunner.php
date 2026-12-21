<?php

namespace App\Modules\Studio;

use App\Modules\Studio\Ai\BrandAi;
use App\Modules\Studio\Ai\Images;
use App\Modules\Studio\Ai\Llm;
use App\Modules\Studio\Ai\Strategy;
use App\Modules\Studio\Ai\Ugc;
use App\Modules\Studio\Ai\Video;
use App\Modules\Studio\Ai\Week;
use App\Modules\Studio\Models\StudioRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

// Runs one queued studio_jobs row (the long part of studio-generate/strategy/week/video/ugc/brand-ai). Credits were reserved
// when the job was created; any failure marks the job failed and refunds once (Credits::fail). Safe to run twice: only a
// 'queued' job is claimed, and a job that timed out meanwhile (stale refund) is never marked done.
class JobRunner
{
    public static function run(string $jobId): void
    {
        if (DB::table('studio_jobs')->where(['id' => $jobId, 'status' => 'queued'])->update(['status' => 'running']) !== 1) {
            return;
        }
        $job = StudioRow::t('studio_jobs')->findOrFail($jobId);
        $uploaded = [];
        try {
            $in = $job->input;
            $out = match ($in['task'] ?? ($job->kind === 'strategy' ? 'strategy' : $job->kind)) {
                'strategy' => self::strategy($job, $in),
                'directions' => self::directions($in),
                'read-guideline' => self::guideline($job, $in),
                'week' => self::week($job, $in),
                'image', 'carousel' => self::images($job, $in, $uploaded),
                'video' => self::video($job, $in),
                'ugc' => self::ugc($job, $in),
            };
            $done = DB::table('studio_jobs')->where(['id' => $jobId, 'status' => 'running'])
                ->update(['status' => 'done', 'output' => json_encode($out), 'finished_at' => now()]);
            if ($done !== 1) { // timed out and refunded while we worked: keep nothing
                self::cleanup($jobId, $uploaded);
            }
        } catch (Throwable $e) {
            Log::error('studio job failed', ['job' => $jobId, 'kind' => $job->kind, 'error' => $e->getMessage()]);
            self::cleanup($jobId, $uploaded);
            Credits::fail($jobId); // never put provider text in the row: it can carry secrets
        }
    }

    private static function cleanup(string $jobId, array $paths): void
    {
        DB::table('studio_assets')->where('job_id', $jobId)->delete();
        $paths && Storage::disk(config('studio.disk'))->delete($paths);
    }

    private static function brand(string $agency, mixed $id, array $cols = ['id', 'name', 'tone', 'notes']): object
    {
        return DB::table('studio_brands')->where(['id' => $id, 'agency_id' => $agency])->first($cols) ?? throw new RuntimeException('brand not found');
    }

    private static function ask(string $model, array $p, array $schema, int $max, ?array $attachment = null): string
    {
        return Llm::json($model, $p['system'], $p['user'], $schema, 'medium', $max, $attachment) ?? throw new RuntimeException('model returned nothing');
    }

    private static function strategy(object $job, array $in): array
    {
        $brand = self::brand($job->agency_id, $in['brandId']);
        $raw = self::ask(Llm::REPLY_MODEL, Strategy::prompt($brand, $in['businessInfo'], $in['competitors'] ?? [], 'ar'), Strategy::schema(), 4096);
        $content = Strategy::parse($raw);
        $row = StudioRow::t('studio_strategies')->create(['agency_id' => $job->agency_id, 'brand_id' => $brand->id, 'content' => $content, 'created_at' => now()]);

        return ['strategyId' => $row->id, 'strategy' => $row->fresh()->toArray()];
    }

    private static function directions(array $in): array
    {
        $p = BrandAi::directionsPrompt($in['category'], $in['description'], $in['vibe'], $in['language'] ?? 'ar');

        return ['action' => 'directions', 'directions' => BrandAi::parseDirections(self::ask(Llm::REPLY_MODEL, $p, BrandAi::directionsSchema(), 3000))];
    }

    private static function guideline(object $job, array $in): array
    {
        $mime = BrandAi::guidelineMediaType($job->agency_id, $in['path']) ?? throw new RuntimeException('file not allowed');
        self::brand($job->agency_id, $in['brandId']);
        $disk = Storage::disk(config('studio.disk'));
        if (! $disk->exists($in['path']) || $disk->size($in['path']) > 20 * 1024 * 1024) {
            throw new RuntimeException('file missing or too large');
        }
        $raw = self::ask(Llm::REPLY_MODEL, ['system' => BrandAi::GUIDELINE_SYSTEM, 'user' => 'Extract the brand details from this document.'], BrandAi::guidelineSchema(), 2048,
            ['mediaType' => $mime, 'base64' => base64_encode($disk->get($in['path']))]);

        return ['action' => 'read-guideline', 'guideline' => BrandAi::parseGuideline($raw)];
    }

    private static function week(object $job, array $in): array
    {
        $agency = $job->agency_id;
        $brand = self::brand($agency, $in['brandId']);
        $old = ! empty($in['regenerate'])
            ? DB::table('studio_posts')->where(['brand_id' => $brand->id, 'agency_id' => $agency, 'week_start' => $in['weekStart']])->whereIn('status', ['draft', 'skipped'])->pluck('id')->all()
            : [];
        $strat = DB::table('studio_strategies')->where(['brand_id' => $brand->id, 'agency_id' => $agency])->orderByDesc('created_at')->first();
        $content = $strat ? json_decode($strat->content, true) : null;
        $strategy = isset($content['calendar']) ? $content : null;
        $index = $strat ? Week::weekIndex($in['weekStart'], $strat->created_at) : 1;
        $hints = Week::hintsText(DB::table('studio_insights')->where('brand_id', $brand->id)->orderByDesc('computed_at')->first(['summary', 'traits']));
        $p = Week::prompt($brand, $strategy, $index, $in['language'] ?? 'ar', (int) ($in['count'] ?? 5));
        $raw = self::ask(Llm::CLASSIFIER_MODEL, ['system' => $p['system'], 'user' => $hints ? $p['user']."\n\n".$hints : $p['user']], Week::schema(), 8192);

        $posts = [];
        foreach (Week::parse($raw) as $x) {
            unset($x['day']);
            $post = Posts::create($x + ['agency_id' => $agency, 'brand_id' => $brand->id, 'strategy_id' => $strat->id ?? null, 'week_start' => $in['weekStart'], 'ai_generated' => true], $job->created_by);
            try {
                if (Reviews::queue($post->id)) {
                    $post->refresh();
                }
            } catch (Throwable $e) { // stays a draft: the owner still has to approve it
                Log::error('studio review queue failed', ['post' => $post->id]);
            }
            $posts[] = $post->id;
        }
        $old && DB::table('studio_posts')->whereIn('id', $old)->delete();

        return ['posts' => count($posts), 'postIds' => $posts];
    }

    private static function images(object $job, array $in, array &$uploaded): array
    {
        $count = $job->kind === 'carousel' ? 5 : 1;
        $ids = [];
        $cost = 0;
        $disk = Storage::disk(config('studio.disk'));
        for ($i = 0; $i < $count; $i++) {
            $prompt = $count > 1 ? trim($in['prompt'])."\n(Slide ".($i + 1)." of $count, same visual style.)" : $in['prompt'];
            $r = Images::generate($prompt, $job->quality, $in['aspectRatio'] ?? '1:1');
            $cost += $r['cost'];
            $ext = ['image/svg+xml' => 'svg', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$r['contentType']] ?? 'bin';
            $path = "{$job->agency_id}/generated/{$job->id}-".($i + 1).".$ext";
            $disk->put($path, $r['bytes']);
            $uploaded[] = $path;
            $ids[] = StudioRow::t('studio_assets')->create(['agency_id' => $job->agency_id, 'job_id' => $job->id, 'kind' => 'image', 'storage_path' => $path,
                'meta' => ['slide' => $i + 1, 'of' => $count, 'provider' => $r['provider'], 'contentType' => $r['contentType'], 'aspectRatio' => $in['aspectRatio'] ?? '1:1'],
                'approved' => false, 'created_at' => now()])->id;
        }

        return ['assetIds' => $ids, 'cost' => $cost];
    }

    private static function video(object $job, array $in): array
    {
        $brand = self::brand($job->agency_id, $in['brandId']);
        $lang = $in['language'] ?? 'ar';
        $sb = Video::parse(self::ask(Llm::REPLY_MODEL, Video::prompt($brand, $in['brief'], $in['durationSec'], $lang), Video::schema(), 4096));

        return ['storyboard' => $sb, 'needs_render' => true, 'language' => $lang]; // rendering is not decided: the job only plans
    }

    private static function ugc(object $job, array $in): array
    {
        $brand = self::brand($job->agency_id, $in['brandId'], ['id', 'name', 'tone']);
        $dur = Ugc::clamp($in['durationSec']);
        $script = Ugc::parse(self::ask(Llm::REPLY_MODEL, Ugc::prompt($brand, $in['productInfo'], $in['dialect'], $dur), Ugc::schema(), 1024), $in['dialect'], $dur);
        if (config('studio.ugc_provider') !== 'fake') {
            throw new RuntimeException('UGC avatar provider is not configured');
        }

        return ['script' => $script, 'needs_render' => true, 'ai_generated' => true, 'disclosure' => Ugc::disclosures(),
            'render' => ['provider' => 'fake', 'placeholder' => true, 'providerJobId' => null, 'cost' => 0], 'characterId' => $in['characterId'] ?? null];
    }
}
