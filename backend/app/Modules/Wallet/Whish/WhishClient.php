<?php

namespace App\Modules\Wallet\Whish;

use Illuminate\Support\Facades\Http;
use RuntimeException;

// Whish Pay API v2.0.0 (developers.whish.money). Every call answers HTTP 200; the outcome is in status + code,
// and code "500" means "unknown yet", not "failed".
class WhishClient
{
    public const SANDBOX = 'https://partner.api.sbx.whish.money/itel-service/api';

    private const LIMITS = [
        'USD' => ['min' => 1, 'max' => 10000, 'decimals' => 2],
        'LBP' => ['min' => 1000, 'max' => 1_000_000_000, 'decimals' => 0],
    ];

    public function __construct(private array $config) {}

    /** The amount as Whish wants it ("12.50" USD, "150000" LBP), or an error message. */
    public static function amount(mixed $amount, string $currency): array
    {
        $l = self::LIMITS[$currency] ?? null;
        if (! $l) {
            return ['error' => 'Whish Pay accepts USD or LBP wallets only'];
        }
        if (! is_int($amount) && ! is_float($amount)) {
            return ['error' => 'Enter an amount'];
        }
        $scale = 10 ** $l['decimals'];
        if (abs(round($amount * $scale) - $amount * $scale) > 1e-6) {
            return ['error' => $l['decimals'] ? 'Use at most two decimal places' : 'LBP amounts take no decimals'];
        }
        if ($amount < $l['min']) {
            return ['error' => "The minimum is {$l['min']} {$currency}"];
        }
        if ($amount > $l['max']) {
            return ['error' => "The most at once is {$l['max']} {$currency}"];
        }

        return ['value' => number_format($amount, $l['decimals'], '.', '')];
    }

    private function call(string $path, array $body): array
    {
        foreach (['channel', 'secret', 'website_url'] as $k) {
            if (empty($this->config[$k])) {
                throw new RuntimeException('Whish Pay is not configured');
            }
        }
        $res = Http::withHeaders([
            'channel' => $this->config['channel'],
            'secret' => $this->config['secret'],
            'websiteUrl' => $this->config['website_url'],
        ])->withUserAgent($this->config['user_agent'] ?: 'WOB/1.0 (https://'.$this->config['website_url'].')')
            ->acceptJson()->timeout(20)
            ->post(rtrim($this->config['base_url'] ?: self::SANDBOX, '/').$path, $body);

        $json = $res->json();
        if (! is_array($json)) {
            throw new RuntimeException("Whish answered HTTP {$res->status()} without JSON");
        }

        return $json;
    }

    /** Creates the payment and returns the Whish-hosted payment link. */
    public function createPayment(string $externalId, string $amount, string $currency, string $invoice, string $callbackUrl, string $returnUrl): string
    {
        $r = $this->call('/payment/whish', [
            'amount' => $amount,
            'currency' => $currency,
            'invoice' => $invoice,
            'externalId' => $externalId,
            'successCallbackUrl' => $callbackUrl,
            'failureCallbackUrl' => $callbackUrl,
            'successRedirectUrl' => $returnUrl,
            'failureRedirectUrl' => $returnUrl,
        ]);
        if (($r['status'] ?? false) !== true) {
            throw new RuntimeException('Whish create failed: '.($r['code'] ?? 'unknown'));
        }
        $url = $r['data']['collectUrl'] ?? null;
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new RuntimeException('Whish returned no payment link');
        }

        return $url;
    }

    /** Read-only credentials check: the account balance for one currency, as Whish's raw answer. */
    public function balance(string $currency): array
    {
        $res = Http::withHeaders([
            'channel' => $this->config['channel'],
            'secret' => $this->config['secret'],
            'websiteUrl' => $this->config['website_url'],
        ])->withUserAgent($this->config['user_agent'] ?: 'WOB/1.0 (https://'.$this->config['website_url'].')')
            ->acceptJson()->timeout(20)
            ->get(rtrim($this->config['base_url'] ?: self::SANDBOX, '/').'/payment/account/balance', ['currency' => $currency]);

        return ['http' => $res->status()] + (is_array($res->json()) ? $res->json() : []);
    }

    /** pending | success | failed | refunded | unknown, or null when Whish can't say right now. */
    public function status(string $currency, string $externalId): ?string
    {
        $r = $this->call('/payment/collect/status', ['currency' => $currency, 'externalId' => $externalId]);
        if (($r['status'] ?? false) !== true) {
            $code = (string) ($r['code'] ?? '');

            // Nothing was ever created under this id, so it can never be paid.
            return in_array($code, ['external_id.not_exists', 'collect.not_exists'], true) ? 'failed' : null;
        }
        $s = $r['data']['collectStatus'] ?? null;

        return in_array($s, ['pending', 'success', 'failed', 'refunded'], true) ? $s : 'unknown';
    }
}
