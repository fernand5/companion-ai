<?php

namespace App\Services\Tools;

use App\Models\User;
use App\Services\Fitness\ActivityService;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class LogActivityTool implements AiTool
{
    public function __construct(
        private readonly ActivityService $activityService,
        private readonly CoachOperation $operation,
    ) {}

    public function name(): string
    {
        return 'log_activity';
    }

    public function description(): string
    {
        return 'Log a completed activity: steps, treadmill/cardio, sport, or recovery check-in. '
            .'For strength workouts with individual exercises, use log_workout instead. For body weight, use update_weight.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'type' => ['type' => 'string', 'description' => 'One of: steps, treadmill, sport, recovery.'],
                'logged_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD of when it actually happened. Defaults to today; must not be in the future.'],
                'occurrence' => ['type' => 'integer', 'description' => 'Leave out. Use 2 or more only when the user says they did an identical session again that same day.'],
                'duration_minutes' => ['type' => 'integer'],
                'distance_km' => ['type' => 'number', 'description' => 'Distance covered in km (treadmill or sport only). Omit if the user did not say; never estimate it.'],
                'intensity' => ['type' => 'string', 'description' => 'low, moderate, or high.'],
                'notes' => ['type' => 'string'],
                'metadata' => [
                    'type' => 'object',
                    'description' => 'Type-specific details, e.g. {"steps": 6200} or {"sport": "Football", "format": "match"} '
                        .'or {"intervals": [{"minutes":12,"speed_kmh":9}]} or {"energy":4,"soreness":2,"sleep_hours":7.5}.',
                ],
            ],
            'required' => ['type'],
        ];
    }

    public function execute(array $arguments, User $user): mixed
    {
        // The identity of this save is the application's, never the model's.
        $arguments['client_request_id'] = $this->operation->requestId($user, $this->name(), $this->identity($user, $arguments), (int) ($arguments['occurrence'] ?? 1));

        try {
            $log = $this->activityService->log($user, $arguments);
        } catch (ValidationException $e) {
            return ['error' => implode(' ', $e->validator->errors()->all())];
        } catch (InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        }

        return [
            // Said plainly so the model does not report a second entry.
            ...($log->wasRecentlyCreated ? [] : ['already_recorded' => true]),
            ...GetRecentActivityTool::present($log),
        ];
    }

    /**
     * What makes one entry that entry: kind, date and amounts, not its notes.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<int, mixed>
     */
    private function identity(User $user, array $arguments): array
    {
        $metadata = is_array($arguments['metadata'] ?? null) ? $arguments['metadata'] : [];
        $number = fn (mixed $value): ?float => is_numeric($value) ? (float) $value : null;

        return [
            (string) ($arguments['type'] ?? ''),
            (string) ($arguments['logged_date'] ?? $user->localToday()),
            $number($arguments['duration_minutes'] ?? null),
            $number($arguments['distance_km'] ?? $metadata['distance_km'] ?? null),
            $number($metadata['steps'] ?? null),
            mb_strtolower((string) ($metadata['sport'] ?? '')),
            $metadata['intervals'] ?? null,
        ];
    }
}
