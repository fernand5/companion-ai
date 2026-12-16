<?php

namespace App\Http\Resources;

use App\Services\Ai\AiEligibility;
use App\Services\Legal\ConsentService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $access = app(AiEligibility::class)->for($this->resource);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'timezone' => $this->timezone,
            'locale' => $this->appLocale()->value,
            // Whether the AI coach is open to this account, and if not why. Informational: the server enforces it.
            'ai_access' => ['allowed' => $access->allowed(), 'reason' => $access->value],
            // Only an account with no age standing, and only when the operator allows self-confirmation.
            'age_confirmation_available' => $this->ageStatus === null && (bool) config('ai.self_attestation_for_existing'),
            // Documents whose current version this account has not acknowledged yet.
            'pending_documents' => app(ConsentService::class)->pending($this->resource),
            'onboarding' => ['status' => $this->onboarding_status ?? 'completed', 'step' => (int) ($this->onboarding_step ?? 0)],
            // What this deployment currently allows, so the screens can say so instead of failing at the click.
            'features' => [
                'voiding' => (bool) config('fitness.voiding_enabled'),
                'account_deletion' => (bool) config('account.deletion_enabled') && ! ($this->ageStatus?->isRestricted() ?? false),
            ],
        ];
    }
}
