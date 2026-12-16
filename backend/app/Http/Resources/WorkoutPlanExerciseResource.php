<?php

namespace App\Http\Resources;

use App\Models\ExerciseImage;
use App\Models\WorkoutPlanExercise;
use App\Services\Fitness\PlanWeightWarnings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WorkoutPlanExerciseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Only read the image when it was eager-loaded, so a list of
        // exercises can never trigger one query per row.
        $image = $this->relationLoaded('exerciseImage') ? $this->exerciseImage : null;

        return [
            'id' => $this->id,
            'exercise_name' => $this->exercise_name,
            'planned_sets' => $this->planned_sets,
            'planned_reps' => $this->planned_reps,
            'planned_weight_kg' => $this->planned_weight_kg !== null ? (float) $this->planned_weight_kg : null,
            'planned_duration_seconds' => $this->planned_duration_seconds,
            'position' => $this->position,
            'status' => $this->status,
            'actual_sets' => $this->actual_sets,
            'actual_reps' => $this->actual_reps,
            'actual_weight_kg' => $this->actual_weight_kg !== null ? (float) $this->actual_weight_kg : null,
            'actual_duration_seconds' => $this->actual_duration_seconds,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'notes' => $this->notes,
            // What the user actually did, kept separate from the targets above.
            'performance' => $this->relationLoaded('performance') && $this->performance ? [
                'recorded_as' => $this->performance->recorded_as ?? 'migrated',
                'sets' => $this->performance->relationLoaded('performedSets')
                    ? $this->performance->performedSets->map(fn ($s) => [
                        'set_number' => $s->set_number,
                        'reps' => $s->reps,
                        'weight_kg' => $s->weight_kg !== null ? (float) $s->weight_kg : null,
                        'duration_seconds' => $s->duration_seconds,
                        'completed' => $s->completed,
                    ])->values()
                    : [],
            ] : null,
            // Sets entered and then unticked: shown so they can be logged or discarded, and counted nowhere.
            'draft' => $this->draft_performance !== null ? ['sets' => $this->draft_performance['sets']] : null,
            // 'evidence_removed' when an upcoming weight rests on records that are gone. The weight is not changed.
            'load_warning' => $this->loadWarning($request),
            'image_url' => $image?->status === ExerciseImage::STATUS_READY ? $image->image_url : null,
            'image_status' => $image?->status,
        ];
    }

    private function loadWarning(Request $request): ?string
    {
        $user = $request->user();

        if ($user === null || $this->planned_weight_kg === null || $this->status !== WorkoutPlanExercise::STATUS_PENDING) {
            return null;
        }

        $warnings = app(PlanWeightWarnings::class);
        // Worked out once per request, not once per exercise.
        $ceilings = $request->attributes->get('removed_evidence') ?? $warnings->ceilings($user);
        $request->attributes->set('removed_evidence', $ceilings);

        return $ceilings === [] ? null : $warnings->for($user, $this->workoutPlan, $this->resource, $ceilings);
    }
}
