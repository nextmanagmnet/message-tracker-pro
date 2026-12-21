<?php

namespace App\Modules\Studio\Ai;

use Illuminate\Support\Facades\Http;
use RuntimeException;

// Image generators behind one call. Owners only ever see quality (fast|best). Our own renderer draws text, so prompts forbid it.
class Images
{
    public const NO_TEXT_RULE = 'No text, no letters, no words, no numbers, no logos, no watermarks anywhere in the image.';

    private const SIZES = ['1:1' => [1024, 1024], '4:5' => [1024, 1280], '9:16' => [1080, 1920], '16:9' => [1920, 1080]];

    private const HF_MODELS = ['fast' => 'z-image/turbo', 'best' => 'higgsfield-ai/soul/v2/standard'];

    private const HF = 'https://api.higgsfield.ai';

    public static function withRule(string $prompt): string
    {
        $p = trim($prompt);

        return str_contains($p, self::NO_TEXT_RULE) ? $p : "$p\n\n".self::NO_TEXT_RULE;
    }

    /** @return array{bytes: string, contentType: string, cost: float, provider: string} */
    public static function generate(string $prompt, string $quality, string $aspect): array
    {
        $prompt = self::withRule($prompt);

        return config("studio.image_provider.$quality") === 'higgsfield'
            ? self::higgsfield($prompt, $quality, $aspect)
            : self::fake($prompt, $quality, $aspect);
    }

    // Deterministic placeholder (SVG, no text): works without keys.
    private static function fake(string $prompt, string $quality, string $aspect): array
    {
        $h = crc32("$prompt|$quality|$aspect");
        [$w, $ht] = self::SIZES[$aspect];
        $svg = "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"$w\" height=\"$ht\" viewBox=\"0 0 $w $ht\"><defs><linearGradient id=\"g\" x1=\"0\" y1=\"0\" x2=\"1\" y2=\"1\">"
            .'<stop offset="0" stop-color="hsl('.($h % 360).' 60% 55%)"/><stop offset="1" stop-color="hsl('.(($h >> 9) % 360).' 60% 35%)"/></linearGradient></defs><rect width="100%" height="100%" fill="url(#g)"/></svg>';

        return ['bytes' => $svg, 'contentType' => 'image/svg+xml', 'cost' => 0.0, 'provider' => 'fake'];
    }

    // Higgsfield: submit, poll status, download the first image over https only (credentials never sent to the download URL).
    private static function higgsfield(string $prompt, string $quality, string $aspect): array
    {
        $id = config('studio.higgsfield.key_id');
        $secret = config('studio.higgsfield.key_secret');
        if (! $id || ! $secret) {
            throw new RuntimeException('Higgsfield provider is not configured');
        }
        $aspect = $aspect === '4:5' ? '3:4' : $aspect;
        $body = $quality === 'fast' ? ['prompt' => mb_substr($prompt, 0, 800), 'aspect_ratio' => $aspect, 'resolution' => '1k']
            : ['prompt' => $prompt, 'aspect_ratio' => $aspect, 'resolution' => '1080p', 'batch_size' => 1];
        $api = Http::withHeaders(['Authorization' => "Key $id:$secret", 'Accept' => 'application/json'])->timeout(20);
        $sub = $api->withHeaders(['Idempotency-Key' => (string) \Illuminate\Support\Str::uuid()])->post(self::HF.'/'.self::HF_MODELS[$quality], $body);
        $rid = (string) $sub->json('request_id');
        if (! $sub->ok() || $rid === '') {
            throw new RuntimeException('Higgsfield submit failed');
        }
        $deadline = time() + 180;
        $wait = 2;
        while (true) {
            $s = $api->get(self::HF.'/requests/'.rawurlencode($rid).'/status');
            if (! $s->ok()) {
                throw new RuntimeException('Higgsfield status check failed');
            }
            $status = $s->json('status');
            if ($status === 'completed') {
                $url = $s->json('images.0.url');
                if (! is_string($url) || ! str_starts_with($url, 'https://')) {
                    throw new RuntimeException('Higgsfield completed without a valid https output URL');
                }
                $dl = Http::timeout(20)->get($url);
                if (! $dl->ok() || strlen($dl->body()) > 25 * 1024 * 1024) {
                    throw new RuntimeException('Higgsfield download failed');
                }

                return ['bytes' => $dl->body(), 'contentType' => explode(';', $dl->header('Content-Type') ?: 'image/png')[0], 'cost' => 0.0, 'provider' => 'higgsfield'];
            }
            if (in_array($status, ['failed', 'nsfw', 'canceled'], true)) {
                throw new RuntimeException("Higgsfield request $status");
            }
            if (time() + $wait > $deadline) {
                throw new RuntimeException('Higgsfield request timed out');
            }
            sleep($wait);
            $wait = min(10, (int) round($wait * 1.5));
        }
    }
}
