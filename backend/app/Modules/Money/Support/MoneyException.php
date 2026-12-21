<?php

namespace App\Modules\Money\Support;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

// A refusal the caller can act on: {error, code?} with a 4xx status (same body as the edge functions).
class MoneyException extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $errorCode = null, public readonly int $status = 400, public readonly ?string $detail = null)
    {
        parent::__construct($message);
    }

    // Ledger / wallet rules that surface as RuntimeException('<key>').
    private const KNOWN = [
        'insufficient_funds' => ["Your wallet doesn't have enough for this amount and fee", 'insufficient_funds', 400],
        'currency_mismatch' => ["This ad account's currency differs from your wallet's currency", 'currency_mismatch', 400],
        'below_minimum' => ['That is below the minimum top-up', 'below_minimum', 400],
    ];

    /** Our own refusal, or one of the known wallet errors; anything else is a real bug and stays an exception. */
    public static function wrap(Throwable $e): Throwable
    {
        if ($e instanceof self) {
            return $e;
        }
        if ($e instanceof UniqueConstraintViolationException) {
            return new self('A request for this ad account is already waiting', 'already_pending', 409);
        }
        if ($k = self::KNOWN[$e->getMessage()] ?? null) {
            return new self(...$k);
        }

        return $e;
    }

    public function response(): JsonResponse
    {
        return response()->json(array_filter(['error' => $this->getMessage(), 'code' => $this->errorCode]), $this->status);
    }
}
