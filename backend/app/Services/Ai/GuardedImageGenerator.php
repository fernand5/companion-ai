<?php

namespace App\Services\Ai;

use App\Services\Ai\Contracts\ImageGenerator;
use App\Services\Ai\DTOs\GeneratedImage;

final class GuardedImageGenerator implements ImageGenerator
{
    public function __construct(private readonly ImageGenerator $inner, private readonly AiEligibility $eligibility) {}

    public function generate(string $prompt): GeneratedImage
    {
        $this->eligibility->assertAuthorized();

        return $this->inner->generate($prompt);
    }
}
