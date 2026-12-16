<?php

namespace App\Providers;

use App\Services\Ai\AiEligibility;
use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\Contracts\ImageGenerator;
use App\Services\Ai\GeminiImageGenerator;
use App\Services\Ai\GeminiProvider;
use App\Services\Ai\GuardedAiProvider;
use App\Services\Ai\GuardedImageGenerator;
use Illuminate\Support\ServiceProvider;

class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped, not singleton: the clearance an account earned in one request must not carry into the next one
        // (a queue worker or a long-lived process reuses the container between jobs).
        $this->app->scoped(AiEligibility::class);

        // Both providers sit behind a gate that refuses to call out unless the current request cleared the account.
        $this->app->scoped(AiProvider::class, function ($app) {
            return new GuardedAiProvider(match (config('ai.provider', 'gemini')) {
                default => new GeminiProvider(
                    apiKey: config('ai.api_key'),
                    model: config('ai.model'),
                ),
            }, $app->make(AiEligibility::class));
        });

        $this->app->scoped(ImageGenerator::class, function ($app) {
            return new GuardedImageGenerator(new GeminiImageGenerator(
                apiKey: config('ai.api_key'),
                model: config('ai.image_model'),
            ), $app->make(AiEligibility::class));
        });
    }
}
