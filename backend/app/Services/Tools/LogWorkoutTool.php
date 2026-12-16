<?php

namespace App\Services\Tools;

use App\Models\User;
use App\Services\Fitness\WorkoutService;
use App\Support\ExerciseSlug;
use Illuminate\Validation\ValidationException;

class LogWorkoutTool implements AiTool
{
    public function __construct(
        private readonly WorkoutService $workoutService,
        private readonly CoachOperation $operation,
    ) {}

    public function name(): string
    {
        return 'log_workout';
    }

    public function description(): string
    {
        return 'Log a completed strength workout session with its individual exercises (sets, reps, weight).';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'logged_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD of when it actually happened. Defaults to today; must not be in the future.'],
                'duration_minutes' => ['type' => 'integer'],
                'occurrence' => ['type' => 'integer', 'description' => 'Leave out. Use 2 or more only when the user says they did an identical session again that same day.'],
                'notes' => ['type' => 'string'],
                'exercises' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'exercise_name' => ['type' => 'string'],
                            'sets' => ['type' => 'integer'],
                            'reps' => ['type' => 'integer'],
                            'weight_kg' => ['type' => 'number'],
                            'duration_seconds' => ['type' => 'integer'],
                            'notes' => ['type' => 'string'],
                        ],
                        'required' => ['exercise_name'],
                    ],
                ],
            ],
            'required' => [],
        ];
    }

    public function execute(array $arguments, User $user): mixed
    {
        // The identity of this save is the application's, never the model's.
        $arguments['client_request_id'] = $this->operation->requestId($user, $this->name(), $this->identity($user, $arguments), (int) ($arguments['occurrence'] ?? 1));

        try {
            $session = $this->workoutService->log($user, $arguments);
        } catch (ValidationException $e) {
            return ['error' => implode(' ', $e->validator->errors()->all())];
        }

        return [
            // Said plainly so the model does not report a second workout.
            ...($session->wasRecentlyCreated ? [] : ['already_recorded' => true]),
            'date' => $session->logged_date->toDateString(),
            'duration_minutes' => $session->duration_minutes,
            'exercises' => $session->exercises->map(fn ($e) => [
                'exercise_name' => $e->exercise_name,
                'sets' => $e->sets,
                'reps' => $e->reps,
                'weight_kg' => $e->weight_kg !== null ? (float) $e->weight_kg : null,
            ])->all(),
        ];
    }

    /**
     * What makes one session that session: its date and what was done, not its notes or wording.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<int, mixed>
     */
    private function identity(User $user, array $arguments): array
    {
        $number = fn (mixed $value): ?float => is_numeric($value) ? (float) $value : null;
        $exercises = array_map(fn (mixed $e) => [
            ExerciseSlug::from((string) ($e['exercise_name'] ?? '')),
            $number($e['sets'] ?? null), $number($e['reps'] ?? null), $number($e['weight_kg'] ?? null), $number($e['duration_seconds'] ?? null),
        ], array_values(array_filter((array) ($arguments['exercises'] ?? []), 'is_array')));
        sort($exercises);

        return [(string) ($arguments['logged_date'] ?? $user->localToday()), $exercises];
    }
}
