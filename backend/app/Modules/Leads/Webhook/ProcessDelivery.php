<?php

namespace App\Modules\Leads\Webhook;

use App\Modules\Leads\Models\WhatsappNumber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

// One verified webhook delivery (meta | evolution | green), stored off the request. Safe to retry: MessageHandler dedupes on external_id.
class ProcessDelivery implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public string $kind, public array $body) {}

    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(MessageHandler $handler): void
    {
        match ($this->kind) {
            'meta' => $this->meta($handler),
            'evolution' => $this->evolution($handler),
            'green' => $this->green($handler),
        };
    }

    private function number(?string $key): ?WhatsappNumber
    {
        return $key ? WhatsappNumber::where('phone_number_id', $key)->whereNotNull('client_id')->first() : null;
    }

    private function meta(MessageHandler $handler): void
    {
        foreach ($this->body['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }
                $value = $change['value'] ?? [];
                $num = $this->number($value['metadata']['phone_number_id'] ?? null);
                foreach ($num ? ($value['messages'] ?? []) : [] as $message) {
                    $handler->handle($num, Parser::meta($message));
                }
            }
        }
    }

    private function evolution(MessageHandler $handler): void
    {
        $body = $this->body;
        if (! ($num = $this->number((string) $body['instance']))) {
            return;
        }
        $event = str_replace('_', '.', strtolower((string) $body['event']));
        if ($event === 'connection.update') {
            $s = $body['data']['state'] ?? null;
            if ($s === 'open' || $s === 'close') {
                $num->update(['status' => $s === 'open' ? 'connected' : 'disconnected']);
            }

            return;
        }
        if ($event !== 'messages.upsert') {
            return;
        }
        $data = $body['data'] ?? [];
        foreach (array_is_list($data) && $data ? $data : [$data] as $d) {
            if ($m = Parser::evolution($d)) {
                $handler->handle($num, $m);
            }
        }
    }

    private function green(MessageHandler $handler): void
    {
        $body = $this->body;
        if (! ($num = $this->number((string) ($body['instanceData']['idInstance'] ?? '')))) {
            return;
        }
        if ($body['typeWebhook'] === 'stateInstanceChanged') {
            $num->update(['status' => ($body['stateInstance'] ?? null) === 'authorized' ? 'connected' : 'disconnected']);

            return;
        }
        if ($m = Parser::green($body)) {
            $handler->handle($num, $m);
        }
    }
}
