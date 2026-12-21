<?php

namespace App\Modules\Studio\Ai;

use Illuminate\Support\Facades\Http;
use Throwable;

// One structured-output call to Claude (port of _shared/llm.ts jsonCompletion). Returns the raw JSON text, or null on refusal/failure.
class Llm
{
    public const CLASSIFIER_MODEL = 'claude-haiku-5-5';

    public const REPLY_MODEL = 'claude-opus-5-5';

    public static function available(): bool
    {
        return (bool) config('studio.anthropic_key');
    }

    /** @param array{mediaType: string, base64: string}|null $attachment */
    public static function json(string $model, string $system, string $user, array $schema, string $effort = 'medium', int $maxTokens = 2048, ?array $attachment = null): ?string
    {
        $content = $user;
        if ($attachment) {
            $kind = $attachment['mediaType'] === 'application/pdf' ? 'document' : 'image';
            $content = [
                ['type' => $kind, 'source' => ['type' => 'base64', 'media_type' => $attachment['mediaType'], 'data' => $attachment['base64']]],
                ['type' => 'text', 'text' => $user],
            ];
        }
        try {
            $res = Http::withHeaders(['x-api-key' => config('studio.anthropic_key'), 'anthropic-version' => '2023-06-01'])
                ->timeout(120)->post('https://api.anthropic.com/v1/messages', [
                    'model' => $model, 'max_tokens' => $maxTokens, 'system' => $system,
                    'messages' => [['role' => 'user', 'content' => $content]],
                    'output_config' => ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                ]);
            if (! $res->ok() || $res->json('stop_reason') === 'refusal') {
                return null;
            }
            foreach ($res->json('content', []) as $b) {
                if (($b['type'] ?? '') === 'text') {
                    return $b['text'] ?? null;
                }
            }
        } catch (Throwable) {
            // never log the request: it carries the key
        }

        return null;
    }
}
