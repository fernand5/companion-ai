<?php

namespace App\Services\Tools;

use App\Models\User;
use App\Models\WorkoutPlan;
use App\Services\Fitness\PlanWeightWarnings;
use App\Services\Fitness\WorkoutPlanService;

class GetTodaysPlanTool implements AiTool
{
    public function __construct(private readonly WorkoutPlanService $workoutPlanService) {}

    public function name(): string
    {
        return 'get_todays_plan';
    }

    public function description(): string
    {
        return "Get the user's workout plan for today (or a given date), including each exercise's completion status.";
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, defaults to today.'],
            ],
            'required' => [],
        ];
    }

    public function execute(array $arguments, User $user): mixed
    {
        $date = $arguments['date'] ?? $user->localToday();
        $plan = $this->workoutPlanService->forDate($user, $date);

        if (! $plan) {
            return ['error' => "No plan exists for {$date}."];
        }

        return self::present($plan);
    }

    public static function present(WorkoutPlan $plan): array
    {
        $warnings = app(PlanWeightWarnings::class);
        $user = $plan->user;
        $ceilings = $warnings->ceilings($user);

        return [
            'planned_date' => $plan->planned_date->toDateString(),
            'activity_type' => $plan->activity_type,
            'title' => $plan->title,
            'source' => $plan->source,
            'status' => $plan->status,
            'duration_minutes' => $plan->duration_minutes,
            'reasoning' => $plan->reasoning,
            'reasoning_factors' => $plan->reasoning_factors,
            'notes' => $plan->notes,
            'exercises' => $plan->exercises->map(fn ($exercise) => [
                'exercise_name' => $exercise->exercise_name,
                'planned_sets' => $exercise->planned_sets,
                'planned_reps' => $exercise->planned_reps,
                'planned_weight_kg' => $exercise->planned_weight_kg !== null ? (float) $exercise->planned_weight_kg : null,
                'planned_duration_seconds' => $exercise->planned_duration_seconds,
                'status' => $exercise->status,
                'actual_sets' => $exercise->actual_sets,
                'actual_reps' => $exercise->actual_reps,
                'actual_weight_kg' => $exercise->actual_weight_kg !== null ? (float) $exercise->actual_weight_kg : null,
                ...($warnings->for($user, $plan, $exercise, $ceilings) === null ? [] : [
                    'planned_weight_note' => 'The record this weight came from was removed. Do not treat it as a baseline or repeat it; ask the user before using any weight here.',
                ]),
            ])->all(),
        ];
    }
}
