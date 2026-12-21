<?php

namespace App\Modules\Leads\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

// One structured-output call to the configured model (config('services.llm'), defaults set in LeadsServiceProvider).
// Cheap model classifies chats at volume; the strong one writes customer-facing replies.
class Llm
{
    public static function enabled(): bool
    {
        return filled(config('services.llm.api_key'));
    }

    public static function model(string $role): string
    {
        return config("services.llm.models.$role");
    }

    /**
     * Returns the raw JSON text (validate it with a parser) or null on refusal / API failure.
     *
     * @param  'low'|'medium'|'high'  $effort
     */
    public static function json(string $role, string $system, string $user, array $schema, string $effort = 'low', int $maxTokens = 2048): ?string
    {
        try {
            $res = Http::withHeaders(['x-api-key' => config('services.llm.api_key'), 'anthropic-version' => config('services.llm.version')])
                ->timeout(120)->acceptJson()
                ->post(rtrim(config('services.llm.base_url'), '/').'/v1/messages', [
                    'model' => self::model($role),
                    'max_tokens' => $maxTokens,
                    'system' => $system,
                    'messages' => [['role' => 'user', 'content' => $user]],
                    'output_config' => ['effort' => $effort, 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                ]);
        } catch (Throwable $e) {
            Log::error('LLM call failed: '.$e->getMessage());

            return null;
        }
        if (! $res->successful()) {
            Log::warning('LLM API error '.$res->status());

            return null;
        }
        if ($res->json('stop_reason') === 'refusal') {
            Log::warning('LLM refused', ['category' => $res->json('stop_details.category')]);

            return null;
        }
        foreach ($res->json('content', []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                return $block['text'] ?? null;
            }
        }

        return null;
    }

    /** Recent chat as a plain transcript the model can read. */
    public static function transcript(iterable $messages): string
    {
        $lines = [];
        foreach ($messages as $m) {
            $m = (object) (is_array($m) ? $m : $m->getAttributes());
            $who = $m->direction === 'in' ? 'CUSTOMER' : ($m->author === 'ai' ? 'BUSINESS (assistant)' : 'BUSINESS');
            $lines[] = "$who: {$m->text}";
        }

        return implode("\n", $lines);
    }
}
