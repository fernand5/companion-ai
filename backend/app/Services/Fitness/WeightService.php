<?php

namespace App\Services\Fitness;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class WeightService
{
    /**
     * @return Collection<int, ActivityLog>
     */
    public function history(User $user, int $limit = 30): Collection
    {
        return $user->activityLogs()
            ->where('type', ActivityLog::TYPE_WEIGHT)
            ->orderByDesc('logged_date')
            ->limit($limit)
            ->get();
    }

    /**
     * The measurement that is current: the latest date among entries that are not voided; for two on one date, the
     * one recorded last. The profile's weight is a copy of it.
     */
    public function currentEntry(User $user): ?ActivityLog
    {
        return $user->activityLogs()
            ->where('type', ActivityLog::TYPE_WEIGHT)
            ->orderByDesc('logged_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * After an entry was corrected or voided, brings the profile's copy up to date. `$before` is what was current
     * until then. A profile that no longer matches it was set by the user some other way and is left alone. When no
     * entry remains, the copy is cleared: there is nothing to put in its place, and a number is never made up.
     */
    public function syncProfile(User $user, ?ActivityLog $before): void
    {
        $profile = $user->fitnessProfile()->first();
        $previous = $before?->metadata['weight_kg'] ?? null;

        if ($profile === null || $previous === null || $profile->weight_kg === null
            || abs((float) $profile->weight_kg - (float) $previous) >= 0.05) {
            return;
        }

        $profile->update(['weight_kg' => $this->currentEntry($user)?->metadata['weight_kg'] ?? null]);
    }

    public function update(User $user, array $data): ActivityLog
    {
        $validated = Validator::make($data, [
            'weight_kg' => 'required|numeric|min:20|max:400',
            'logged_date' => ['nullable', 'date', 'before_or_equal:'.$user->localToday()],
            'client_request_id' => 'nullable|uuid',
        ], [
            'logged_date.before_or_equal' => 'logged_date cannot be in the future: this records something that already happened. Upcoming sessions belong in the schedule or the plan.',
        ])->validate();

        return RequestReplay::once($user, ActivityLog::class, $validated['client_request_id'] ?? null, fn () => DB::transaction(function () use ($user, $validated) {
            $log = $user->activityLogs()->create([
                'client_request_id' => $validated['client_request_id'] ?? null,
                'type' => ActivityLog::TYPE_WEIGHT,
                'logged_date' => $validated['logged_date'] ?? $user->localToday(),
                'metadata' => ['weight_kg' => $validated['weight_kg']],
            ]);

            $latest = $this->currentEntry($user);

            if ($latest && $latest->id === $log->id) {
                $user->fitnessProfile()?->update(['weight_kg' => $validated['weight_kg']]);
            }

            return $log;
        }));
    }
}
