<?php

namespace App\Modules\Ads\Support;

use Illuminate\Support\Facades\Http;
use Throwable;

// One structured-output call to the model. Returns the raw JSON text, or null on refusal/failure/no key.
class Llm
{
    public static function has(): bool
    {
        return (bool) config('ads.anthropic_key');
    }

    public static function json(string $model, string $system, string $user, array $schema, string $effort = 'low', int $maxTokens = 2048): ?string
    {
        try {
            $res = Http::withHeaders(['x-api-key' => config('ads.anthropic_key'), 'anthropic-version' => '2023-06-01'])->timeout(60)
                ->post(config('ads.anthropic_url'), [
                    'model' => $model, 'max_tokens' => $maxTokens, 'system' => $system,
                    'messages' => [['role' => 'user', 'content' => $user]],
                    'output_config' => ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                ]);
            if (! $res->ok() || $res->json('stop_reason') === 'refusal') {
                return null;
            }
            foreach ($res->json('content') ?? [] as $b) {
                if (($b['type'] ?? '') === 'text') {
                    return $b['text'] ?? null;
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return null;
    }
}
