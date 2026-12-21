<?php

namespace App\Modules\Leads\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

// Evolution API gateway: one instance per QR-connected WhatsApp line, owned by one client.
class Evolution
{
    public function configured(): bool
    {
        return $this->base() !== '' && (string) config('services.whatsapp.evolution_key') !== '';
    }

    private function base(): string
    {
        return rtrim((string) config('services.whatsapp.evolution_url'), '/');
    }

    private function http(): PendingRequest
    {
        return Http::withHeaders(['apikey' => (string) config('services.whatsapp.evolution_key')])->acceptJson()->asJson()->timeout(30);
    }

    /** @throws RuntimeException on a non-2xx answer */
    public function call(string $method, string $path, array $body = []): array
    {
        $r = $this->http()->send($method, $this->base().$path, $body ? ['json' => $body] : []);
        if (! $r->successful()) {
            Log::error('Evolution error', ['status' => $r->status(), 'path' => $path]);
            throw new RuntimeException("WhatsApp gateway error ({$r->status()})");
        }

        return $r->json() ?? [];
    }

    public function state(string $instance): string
    {
        try {
            $s = $this->call('GET', "/instance/connectionState/$instance");
        } catch (Throwable) {
            return 'close';
        }

        return $s['instance']['state'] ?? $s['state'] ?? 'close';
    }

    /** Like call() but swallows gateway errors (best effort). */
    public function try(string $method, string $path, array $body = []): array
    {
        try {
            return $this->call($method, $path, $body);
        } catch (Throwable) {
            return [];
        }
    }
}
