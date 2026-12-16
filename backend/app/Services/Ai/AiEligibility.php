<?php

namespace App\Services\Ai;

use App\Models\AccountAgeStatus;
use App\Models\User;
use App\Support\OpsLog;

/**
 * The single server-side decision on whether an account may reach the AI provider (Gemini).
 *
 * Why it exists: the provider's terms forbid use in a service likely to be accessed by people under 18, an existing
 * account belongs to a child, and some accounts have never said how old they are. The rule fails closed:
 *
 *  1. no age standing on record            -> not allowed (unconfirmed)
 *  2. restricted by an operator            -> not allowed, whatever else is true
 *  3. profile age present and under 18     -> not allowed (contradicts the confirmation)
 *  4. current AI notice not accepted        -> not allowed (see ConsentService)
 *
 * Every provider entry point calls `authorize()` first. The provider itself (GuardedAiProvider, GuardedImageGenerator)
 * refuses to run unless `authorize()` has succeeded in the current request, so a future caller that forgets still
 * cannot reach Gemini. Hiding a button is never the protection.
 */
class AiEligibility
{
    /** The user the current request has been cleared for. Reset with the request (scoped binding). */
    private ?int $authorizedUserId = null;

    public function __construct(private readonly ConsentGate $consents) {}

    public function for(User $user): AiAccess
    {
        $status = $user->ageStatus;

        if ($status === null) {
            return AiAccess::AgeUnconfirmed;
        }

        if ($status->isRestricted()) {
            return AiAccess::Restricted;
        }

        if ($status->status !== AccountAgeStatus::ADULT) {
            return AiAccess::AgeUnconfirmed;
        }

        $age = $user->fitnessProfile?->age;

        if ($age !== null && $age < 18) {
            return AiAccess::ProfileUnder18;
        }

        if (! $this->consents->aiNoticeAccepted($user)) {
            return AiAccess::NoticeNotAccepted;
        }

        return AiAccess::Allowed;
    }

    /** @throws AiNotPermittedException */
    public function authorize(User $user): void
    {
        $access = $this->for($user);

        if (! $access->allowed()) {
            $this->authorizedUserId = null;

            OpsLog::event('ai.blocked', ['user_id' => $user->id, 'reason' => $access->value], 'warning');

            throw new AiNotPermittedException($access);
        }

        $this->authorizedUserId = $user->id;
    }

    /** Called by the guarded provider on every outgoing call. */
    public function assertAuthorized(): void
    {
        if ($this->authorizedUserId === null) {
            OpsLog::event('ai.blocked', ['user_id' => null, 'reason' => 'no_eligibility_established'], 'error');

            throw new AiNotPermittedException(AiAccess::AgeUnconfirmed);
        }
    }
}
