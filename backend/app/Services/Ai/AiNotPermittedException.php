<?php

namespace App\Services\Ai;

use App\Support\ApiMessages;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * An account is not allowed to reach the AI provider. Raised before anything is read for, or sent to, the provider.
 * It renders itself as a 403 with a stable `code` and `reason`; the words follow the request's language.
 */
class AiNotPermittedException extends RuntimeException
{
    public function __construct(public readonly AiAccess $access)
    {
        parent::__construct('AI is not permitted for this account: '.$access->value);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => ApiMessages::aiNotPermitted($this->access->value),
            'code' => 'ai_not_permitted',
            'reason' => $this->access->value,
        ], 403);
    }
}
