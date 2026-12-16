<?php

namespace App\Services\Fitness;

use App\Models\User;
use App\Models\WorkoutPlan;
use App\Models\WorkoutPlanExercise;
use App\Services\Ai\Authorization\PlanLoadGuard;

/**
 * Flags an upcoming planned weight that rests on records since removed, so it is checked before it is lifted. It only
 * says so: no planned or recorded number is changed.
 */
class PlanWeightWarnings
{
    public const EVIDENCE_REMOVED = 'evidence_removed';

    public function __construct(private readonly PlanLoadGuard $guard) {}

    /** @param  array<string, float>  $ceilings  from PlanLoadGuard::removedEvidenceCeilings() */
    public function for(User $user, WorkoutPlan $plan, WorkoutPlanExercise $exercise, array $ceilings): ?string
    {
        // Only what is still to be done: a finished exercise is history and is not second-guessed.
        if ($exercise->status !== WorkoutPlanExercise::STATUS_PENDING || $plan->planned_date->toDateString() < $user->localToday()) {
            return null;
        }

        $planned = $exercise->planned_weight_kg !== null ? (float) $exercise->planned_weight_kg : null;

        return PlanLoadGuard::restsOnRemovedEvidence($ceilings, $exercise->exercise_slug, $planned) ? self::EVIDENCE_REMOVED : null;
    }

    /** @return array<string, float> */
    public function ceilings(User $user): array
    {
        return $this->guard->removedEvidenceCeilings($user);
    }
}
