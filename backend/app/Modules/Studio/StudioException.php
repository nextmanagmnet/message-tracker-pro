<?php

namespace App\Modules\Studio;

use Exception;
use Illuminate\Http\JsonResponse;

// Same codes the Supabase RPCs raised (STUDIO_*), rendered as {error, code} JSON.
class StudioException extends Exception
{
    private const MAP = [
        'no_credits' => [402, 'Not enough credits'],
        'daily_cap' => [429, 'Daily credit limit reached. Try again tomorrow.'],
        'forbidden' => [403, 'Access denied'],
        'bad_request' => [400, 'Invalid request'],
        'not_found' => [404, 'Not found'],
        'bad_transition' => [409, 'That change is not allowed now'],
        'already_decided' => [409, 'Already decided'],
        'note_required' => [400, 'A note is required'],
        'consent_required' => [403, 'This character has no valid consent'],
        'conflict' => [409, 'Conflict'],
    ];

    public function __construct(public readonly string $codeName, ?string $message = null)
    {
        parent::__construct($message ?? (self::MAP[$codeName][1] ?? 'Error'));
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->getMessage(), 'code' => $this->codeName], self::MAP[$this->codeName][0] ?? 500);
    }
}
