<?php

namespace App\Services\Ai;

use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\DTOs\AiResponse;

/** The real provider behind a gate: no call leaves the application unless the request's account was cleared. */
final class GuardedAiProvider implements AiProvider
{
    public function __construct(private readonly AiProvider $inner, private readonly AiEligibility $eligibility) {}

    public function chat(array $messages, array $tools = [], array $options = []): AiResponse
    {
        $this->eligibility->assertAuthorized();

        return $this->inner->chat($messages, $tools, $options);
    }
}
