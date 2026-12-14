<?php

namespace App\Services\Fitness;

use App\Models\ActivityLog;
use App\Models\Scopes\ExcludeVoided;
use App\Models\User;
use App\Models\WorkoutExercise;
use App\Models\WorkoutPlan;
use App\Models\WorkoutSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Removing and correcting what was recorded. Nothing is deleted: a record is marked voided, which every
 * reader ignores (see ExcludeVoided), and whatever was derived from it is brought up to date in the same
 * transaction. Only an explicit request from the record's owner ever voids anything.
 */
class RecordCorrectionService
{
    public function __construct(
        private readonly WorkoutPlanService $plans,
        private readonly WorkoutService $workouts,
        private readonly WeightService $weights,
    ) {}

    /** Removing a History entry. An entry that stands for a workout takes the whole workout with it. Repeatable. */
    public function voidActivity(User $user, int $activityId): void
    {
        DB::transaction(function () use ($user, $activityId) {
            $log = ActivityLog::withoutGlobalScope(ExcludeVoided::class)->lockForUpdate()->findOrFail($activityId);
            $this->assertOwner($user, $log->user_id);

            if ($log->voided_at !== null) {
                return;
            }

            if ($log->workout_session_id !== null) {
                $this->voidSession($user, $log->workout_session_id);

                return;
            }

            $current = $log->type === ActivityLog::TYPE_WEIGHT ? $this->weights->currentEntry($user) : null;

            $log->forceFill(['voided_at' => now()])->save();

            if ($current !== null) {
                $this->weights->syncProfile($user, $current);
            }

            $this->forgetSummaryFor($user, $log->logged_date->toDateString());
        });
    }

    /** Voiding a workout: the session, its History entry and the plan day it completed. Repeatable. */
    public function voidSession(User $user, int $sessionId): void
    {
        DB::transaction(function () use ($user, $sessionId) {
            $session = WorkoutSession::withoutGlobalScope(ExcludeVoided::class)->lockForUpdate()->findOrFail($sessionId);
            $this->assertOwner($user, $session->user_id);

            if ($session->voided_at !== null) {
                return;
            }

            // Read before the session is voided: afterwards its exercises are hidden.
            $performed = WorkoutExercise::where('workout_session_id', $session->id)->pluck('workout_plan_exercise_id')->filter()->values();
            $plans = WorkoutPlan::where('user_id', $user->id)
                ->where(fn (Builder $query) => $query
                    ->where('workout_session_id', $session->id)
                    ->orWhereHas('exercises', fn (Builder $exercises) => $exercises->whereIn('id', $performed)))
                ->lockForUpdate()
                ->get();

            $session->forceFill(['voided_at' => now()])->save();
            ActivityLog::where('workout_session_id', $session->id)->update(['voided_at' => now()]);

            foreach ($plans as $plan) {
                $this->plans->reopenAfterVoid($user, $plan, $performed->all());
            }

            $this->forgetSummaryFor($user, $session->logged_date->toDateString());
        });
    }

    /**
     * Workouts that still count but have no History entry, which is what the old delete left behind. A day still
     * being ticked off has none by design, so it is not one of them. Listed for the owner to decide; nothing here
     * changes them.
     *
     * @return Collection<int, WorkoutSession>
     */
    public function unlisted(User $user): Collection
    {
        return $user->workoutSessions()
            ->with(['exercises.performedSets', 'exercises.planExercise'])
            ->whereDoesntHave('activityLog')
            ->whereNotIn('id', WorkoutPlan::where('user_id', $user->id)
                ->where('status', WorkoutPlan::STATUS_IN_PROGRESS)
                ->whereNotNull('workout_session_id')
                ->select('workout_session_id'))
            ->orderByDesc('logged_date')
            ->orderByDesc('id')
            ->get();
    }

    /** The owner decided such a workout is real: give it back its History entry. */
    public function listAgain(User $user, int $sessionId): ActivityLog
    {
        return DB::transaction(function () use ($user, $sessionId) {
            $session = WorkoutSession::lockForUpdate()->findOrFail($sessionId);
            $this->assertOwner($user, $session->user_id);

            $plan = WorkoutPlan::where('workout_session_id', $session->id)->first();

            return $this->workouts->ensureMirrorLog($user, $session, plan: $plan);
        });
    }

    /**
     * An edit of a History entry. For a workout, what the entry shows is also what the session says, so a
     * changed date, duration or note reaches both.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $user, ActivityLog $log, array $data): ActivityLog
    {
        return DB::transaction(function () use ($user, $log, $data) {
            $this->assertOwner($user, $log->user_id);
            $before = $log->logged_date->toDateString();
            $current = $log->type === ActivityLog::TYPE_WEIGHT ? $this->weights->currentEntry($user) : null;

            $log->update($data);

            // Historical workout loads are never touched by a change of body weight.
            if ($current !== null) {
                $this->weights->syncProfile($user, $current);
            }

            if ($log->workout_session_id !== null && ($session = WorkoutSession::find($log->workout_session_id))) {
                $session->update(array_intersect_key($data, array_flip(['logged_date', 'duration_minutes', 'notes'])));
            }

            $this->forgetSummaryFor($user, $before);
            $this->forgetSummaryFor($user, $log->logged_date->toDateString());

            return $log;
        });
    }

    /** The stored recap for that week was written from the old records; it is written again when next asked for. */
    private function forgetSummaryFor(User $user, string $date): void
    {
        $user->weeklySummaries()->whereDate('week_start', Carbon::parse($date)->startOfWeek()->toDateString())->delete();
    }

    private function assertOwner(User $user, int $ownerId): void
    {
        abort_unless($ownerId === $user->id, 403);
    }
}
