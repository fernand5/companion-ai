<?php

namespace App\Services\Fitness;

use App\Models\ActivityLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class ActivityService
{
    public const TYPES = [
        ActivityLog::TYPE_STEPS,
        ActivityLog::TYPE_TREADMILL,
        ActivityLog::TYPE_STRENGTH,
        ActivityLog::TYPE_SPORT,
        ActivityLog::TYPE_RECOVERY,
        ActivityLog::TYPE_WEIGHT,
    ];

    /**
     * @return Collection<int, ActivityLog>
     */
    public function recent(User $user, int $days = 7): Collection
    {
        $today = $user->localNow();

        return $this->history($user, $today->copy()->subDays($days - 1)->toDateString(), $today->toDateString());
    }

    /**
     * @return Collection<int, ActivityLog>
     */
    public function forDate(User $user, string $date): Collection
    {
        return $user->activityLogs()
            ->with('completedPlan')
            ->whereDate('logged_date', $date)
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * @return Collection<int, ActivityLog>
     */
    public function history(User $user, ?string $startDate = null, ?string $endDate = null, ?string $type = null): Collection
    {
        $query = $user->activityLogs()->with('completedPlan')->orderByDesc('logged_date')->orderByDesc('created_at');

        if ($startDate) {
            $query->whereDate('logged_date', '>=', $startDate);
        }

        if ($endDate) {
            $query->whereDate('logged_date', '<=', $endDate);
        }

        if ($type) {
            $query->where('type', $type);
        }

        return $query->get();
    }

    /**
     * @return Collection<int, ActivityLog>
     */
    public function today(User $user): Collection
    {
        return $this->forDate($user, $user->localToday());
    }

    public function log(User $user, array $data): ActivityLog
    {
        $validated = Validator::make($data, [
            'type' => 'required|string|in:'.implode(',', self::TYPES),
            'logged_date' => ['nullable', 'date', 'before_or_equal:'.$user->localToday()],
            'duration_minutes' => 'nullable|integer|min:0|max:600',
            'distance_km' => ['nullable', 'numeric', 'min:0', 'max:1000', 'prohibited_unless:type,'.ActivityLog::TYPE_TREADMILL.','.ActivityLog::TYPE_SPORT],
            'intensity' => 'nullable|string|in:low,moderate,high',
            'notes' => 'nullable|string|max:2000',
            'metadata' => ['nullable', 'array', ActivityMetadata::rule()],
            'client_request_id' => 'nullable|uuid',
        ], [
            'logged_date.before_or_equal' => 'logged_date cannot be in the future: this records something that already happened. Upcoming sessions belong in the schedule or the plan.',
        ])->validate();

        if ($validated['type'] === ActivityLog::TYPE_WEIGHT) {
            throw new InvalidArgumentException('Use WeightService to log weight, not ActivityService::log().');
        }

        return RequestReplay::once($user, ActivityLog::class, $validated['client_request_id'] ?? null, fn () => $user->activityLogs()->create([
            'client_request_id' => $validated['client_request_id'] ?? null,
            'type' => $validated['type'],
            'logged_date' => $validated['logged_date'] ?? $user->localToday(),
            'duration_minutes' => $validated['duration_minutes'] ?? null,
            'distance_km' => $validated['distance_km'] ?? $this->distanceFromMetadata($validated),
            'intensity' => $validated['intensity'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'metadata' => $validated['metadata'] ?? null,
        ]));
    }

    /**
     * Older clients and the coach used to put the distance in metadata. When no
     * explicit distance_km was given, a plausible numeric metadata distance for a
     * distance-bearing type is promoted to the column so there is one source of
     * truth; it is the user's own stated number, never an estimate.
     *
     * @param  array<string, mixed>  $validated
     */
    private function distanceFromMetadata(array $validated): ?float
    {
        if (! in_array($validated['type'], [ActivityLog::TYPE_TREADMILL, ActivityLog::TYPE_SPORT], true)) {
            return null;
        }

        $distance = $validated['metadata']['distance_km'] ?? null;

        return is_numeric($distance) && $distance > 0 && $distance <= 1000 ? round((float) $distance, 2) : null;
    }

    /**
     * Aggregate the current week (Mon-Sun) of activity for the coach/dashboard.
     *
     * @return array{
     *   week_start: string, week_end: string,
     *   total_sessions: int, total_duration_minutes: int,
     *   by_type: array<string, int>, total_steps: int
     * }
     */
    public function weeklySummary(User $user, ?Carbon $reference = null): array
    {
        $reference ??= $user->localNow();
        $weekStart = $reference->copy()->startOfWeek();
        $weekEnd = $reference->copy()->endOfWeek();

        $logs = $this->history($user, $weekStart->toDateString(), $weekEnd->toDateString());

        $byType = $logs->groupBy('type')->map->count();

        return [
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'total_sessions' => $logs->whereNotIn('type', [ActivityLog::TYPE_WEIGHT])->count(),
            'total_duration_minutes' => (int) $logs->sum('duration_minutes'),
            'by_type' => $byType->all(),
            'total_steps' => (int) $logs->where('type', ActivityLog::TYPE_STEPS)->sum(fn (ActivityLog $log) => $log->metadata['steps'] ?? 0),
        ];
    }
}
