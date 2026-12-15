<?php

namespace App\Services\Fitness;

use App\Models\ActivityLog;
use App\Models\Scopes\ExcludeVoided;
use App\Models\User;
use App\Models\WorkoutExercise;
use App\Models\WorkoutPlan;
use App\Models\WorkoutPlanExercise;
use App\Models\WorkoutSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
            $this->assertVoidingEnabled();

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
            $this->assertVoidingEnabled();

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

            $session->forceFill(['voided_at' => now(), 'voided_state' => $this->planDayState($plans)])->save();
            ActivityLog::where('workout_session_id', $session->id)->update(['voided_at' => now()]);

            foreach ($plans as $plan) {
                $this->plans->reopenAfterVoid($user, $plan, $performed->all());
            }

            $this->forgetSummaryFor($user, $session->logged_date->toDateString());
        });
    }

    /**
     * The owner's removed workouts, newest removal first, for review and restore. Nothing that calculates
     * anything reads this: it is the one deliberate look past the voided mark.
     *
     * @return Collection<int, WorkoutSession>
     */
    public function removed(User $user): Collection
    {
        return WorkoutSession::withoutGlobalScope(ExcludeVoided::class)
            ->where('user_id', $user->id)
            ->whereNotNull('voided_at')
            ->with(['exercises' => fn ($exercises) => $exercises->withoutGlobalScope('activeSession')->with(['performedSets', 'planExercise'])])
            ->orderByDesc('voided_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();
    }

    /**
     * Puts a removed workout back, only when its owner asks. Repeatable. If its plan day has moved on since, nothing
     * is changed and the reason is given: restoring never writes over what was recorded or decided afterwards.
     */
    public function restoreSession(User $user, int $sessionId): void
    {
        DB::transaction(function () use ($user, $sessionId) {
            $session = WorkoutSession::withoutGlobalScope(ExcludeVoided::class)->lockForUpdate()->findOrFail($sessionId);
            $this->assertOwner($user, $session->user_id);
            $this->assertVoidingEnabled();

            if ($session->voided_at === null) {
                return;
            }

            $performed = WorkoutExercise::withoutGlobalScope('activeSession')
                ->where('workout_session_id', $session->id)->get()->keyBy('workout_plan_exercise_id')->forget('');
            $plans = WorkoutPlan::where('user_id', $user->id)
                ->whereHas('exercises', fn (Builder $exercises) => $exercises->whereIn('id', $performed->keys()))
                ->with('exercises')
                ->lockForUpdate()
                ->get();

            $this->assertNoConflict($session, $plans, $performed->keys()->all());

            $before = $session->voided_state['exercises'] ?? [];
            $session->forceFill(['voided_at' => null, 'voided_state' => null])->save();
            ActivityLog::withoutGlobalScope(ExcludeVoided::class)->where('workout_session_id', $session->id)->update(['voided_at' => null]);

            foreach ($plans as $plan) {
                $this->plans->restoreDay($user, $plan, $session, $before, $performed);
            }

            // A workout with no plan day is listed again as it was.
            if ($plans->isEmpty()) {
                $this->workouts->ensureMirrorLog($user, $session);
            }

            $this->forgetSummaryFor($user, $session->logged_date->toDateString());
        });
    }

    /**
     * @param  \Illuminate\Support\Collection<int, WorkoutPlan>  $plans
     * @param  array<int, int>  $performed  plan exercise ids the removed workout recorded
     */
    private function assertNoConflict(WorkoutSession $session, $plans, array $performed): void
    {
        foreach ($plans as $plan) {
            $date = $plan->planned_date->toDateString();
            $mine = $plan->exercises->whereIn('id', $performed);

            $recordedAgain = WorkoutExercise::whereIn('workout_plan_exercise_id', $mine->pluck('id'))->exists()
                || ($plan->workout_session_id !== null && $plan->workout_session_id !== $session->id);

            if ($recordedAgain) {
                throw ValidationException::withMessages(['workout' => "The plan for {$date} has been recorded again since this workout was removed, so it was not restored."]);
            }

            if ($mine->contains(fn (WorkoutPlanExercise $exercise) => $exercise->status === WorkoutPlanExercise::STATUS_SKIPPED)) {
                throw ValidationException::withMessages(['workout' => "An exercise on {$date} was skipped after this workout was removed. Reset it first, then restore."]);
            }
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, WorkoutPlan>  $plans
     * @return array{exercises: array<int, array<string, mixed>>}
     */
    private function planDayState($plans): array
    {
        return ['exercises' => $plans->flatMap(fn (WorkoutPlan $plan) => $plan->exercises()->get())
            ->mapWithKeys(fn (WorkoutPlanExercise $exercise) => [$exercise->id => [
                'status' => $exercise->status,
                'completed_at' => $exercise->completed_at?->toDateTimeString(),
                'actual_sets' => $exercise->actual_sets,
                'actual_reps' => $exercise->actual_reps,
                'actual_weight_kg' => $exercise->actual_weight_kg !== null ? (float) $exercise->actual_weight_kg : null,
                'actual_duration_seconds' => $exercise->actual_duration_seconds,
            ]])->all()];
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

    /** See config/fitness.php. Only the writes are switched; reads ignore voided records either way. */
    private function assertVoidingEnabled(): void
    {
        if (! config('fitness.voiding_enabled')) {
            throw ValidationException::withMessages(['record' => 'Removing and restoring records is not available right now.']);
        }
    }

    private function assertOwner(User $user, int $ownerId): void
    {
        abort_unless($ownerId === $user->id, 403);
    }
}
