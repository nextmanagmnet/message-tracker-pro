<?php

namespace App\Modules\Money\Http;

use App\Modules\Money\Support\MoneyException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

abstract class MoneyController
{
    protected function body(Request $r): array
    {
        return is_array($j = $r->json()->all()) ? $j : [];
    }

    /** Runs an action, turning wallet refusals into {error, code} responses; anything else is logged and answered with a generic 500. */
    protected function run(callable $fn): JsonResponse
    {
        try {
            $out = $fn();

            return $out instanceof JsonResponse ? $out : response()->json($out);
        } catch (Throwable $e) {
            $e = MoneyException::wrap($e);
            if ($e instanceof MoneyException) {
                return $e->response();
            }
            report($e);

            return response()->json(['error' => 'Something went wrong. Nothing was changed; try again.'], 500);
        }
    }
}
