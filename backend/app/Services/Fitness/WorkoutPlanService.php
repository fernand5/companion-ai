<?php

namespace App\Services\Fitness;

use App\Models\User;
use App\Models\WorkoutExercise;
use App\Models\WorkoutPlan;
use App\Models\WorkoutPlanExercise;
use App\Models\WorkoutSession;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The authoritative "what the coach intended" layer. A WorkoutPlan (with its
 * WorkoutPlanExercises) is a separate, structured entity from freeform
 * workout_sessions logging — it exists so completion can be tracked per
 * exercise and adherence can be computed, without ever making the AI's chat
 * text the source of truth for structured data.
 */
class WorkoutPlanService
{
    public function __construct(private readonly ExercisePerformanceService $performanceService) {}

    public function forDate(User $user, string $date): ?WorkoutPlan
    {
        return $user->workoutPlans()
            ->with(['exercises.exerciseImage', 'exercises.performance.performedSets'])
            ->whereDate('planned_date', $date)
            ->first();
    }

    /**
     * @return Collection<int, WorkoutPlan>
     */
    public function forRange(User $user, string $start, string $end): Collection
    {
        return $user->workoutPlans()
            ->with(['exercises.exerciseImage', 'exercises.performance.performedSets'])
            ->whereDate('planned_date', '>=', $start)
            ->whereDate('planned_date', '<=', $end)
            ->orderBy('planned_date')
            ->get();
    }

    /**
     * Create the plan for a date (today by default). A day that already has a plan is only replaced when the
     * caller passes $replaceExisting = true, which means the USER authorized replacing it (a confirmation they
     * gave, a replacement they asked for outright, or their own edit form). It defaults to false so that no caller
     * replaces a plan by accident or by a model's say-so: it gets PlanReplacementNotAuthorized instead.
     *
     * A plan that is started, partly done, completed or has any recorded performance is never replaced, whatever
     * the caller says; that is checked here, at the write, and not only by whoever decides to call it.
     * Always resets to a fresh "planned" state since the exercises are being replaced.
     */
    public function createOrReplace(User $user, array $data, bool $replaceExisting = false): WorkoutPlan
    {
        $validated = Validator::make($data, [
            'planned_date' => 'nullable|date',
            'activity_type' => 'required|string|in:'.implode(',', array_diff(ActivityService::TYPES, ['weight'])),
            'title' => 'required|string|max:255',
            'source' => 'nullable|string|in:'.implode(',', WorkoutPlan::SOURCES),
            'duration_minutes' => 'nullable|integer|min:0|max:600',
            'reasoning' => 'nullable|string|max:4000',
            'reasoning_factors' => 'nullable|array|max:6',
            'reasoning_factors.*' => 'string|max:255',
            'training_schedule_id' => 'nullable|integer',
            'notes' => 'nullable|string|max:2000',
            'exercises' => 'nullable|array',
            'exercises.*.exercise_name' => 'required_with:exercises|string|max:255',
            'exercises.*.planned_sets' => 'nullable|integer|min:0|max:50',
            'exercises.*.planned_reps' => 'nullable|integer|min:0|max:200',
            'exercises.*.planned_weight_kg' => 'nullable|numeric|min:0|max:500',
            'exercises.*.planned_duration_seconds' => 'nullable|integer|min:0|max:7200',
        ])->validate();

        $plannedDate = $validated['planned_date'] ?? $user->localToday();

        $trainingScheduleId = null;
        if (! empty($validated['training_schedule_id'])) {
            $trainingScheduleId = $user->trainingSchedules()
                ->whereKey($validated['training_schedule_id'])
                ->value('id');
        }

        return DB::transaction(function () use ($user, $validated, $plannedDate, $trainingScheduleId, $replaceExisting) {
            $attributes = [
                'activity_type' => $validated['activity_type'],
                'title' => $validated['title'],
                'source' => $validated['source'] ?? WorkoutPlan::SOURCE_AI,
                'status' => WorkoutPlan::STATUS_PLANNED,
                'duration_minutes' => $validated['duration_minutes'] ?? null,
                'reasoning' => $validated['reasoning'] ?? null,
                'reasoning_factors' => $validated['reasoning_factors'] ?? null,
                'training_schedule_id' => $trainingScheduleId,
                // Replacing the plan invalidates any previously mirrored session —
                // that history stays in workout_sessions, it just stops being "this
                // plan's" outcome until new exercises are completed.
                'workout_session_id' => null,
                'notes' => $validated['notes'] ?? null,
            ];

            // Look up by whereDate() rather than updateOrCreate()'s raw WHERE match —
            // the `date` cast can serialize with a time component on save, which a
            // bare `where('planned_date', ...)` lookup wouldn't match against.
            $plan = $user->workoutPlans()->whereDate('planned_date', $plannedDate)->lockForUpdate()->first();

            // Replacing a plan deletes its exercises. Once any performance has been
            // recorded that would orphan it and double-count the day on the next
            // completion, so a performed day is never replaced; neither is one that was started or finished.
            if ($plan?->hasRecordedPerformance()) {
                throw ValidationException::withMessages([
                    'planned_date' => 'This day already has recorded workout performance, so its plan can no longer be replaced.',
                ]);
            }

            if ($plan && $plan->holdsSetAsideValues()) {
                throw ValidationException::withMessages([
                    'planned_date' => 'This day has sets you entered and then unticked. Log them or discard them before the plan is replaced.',
                ]);
            }

            if ($plan && ! $plan->isReplaceable()) {
                throw ValidationException::withMessages([
                    'planned_date' => 'This day\'s workout has already been started or finished, so its plan can no longer be replaced.',
                ]);
            }

            if ($plan && ! $replaceExisting) {
                throw new PlanReplacementNotAuthorized($plan->planned_date->toDateString());
            }

            if ($plan) {
                $plan->update($attributes);
            } else {
                $plan = $user->workoutPlans()->create($attributes + ['planned_date' => $plannedDate]);
            }

            $plan->exercises()->delete();

            foreach (($validated['exercises'] ?? []) as $position => $exercise) {
                $plan->exercises()->create([
                    'exercise_name' => $exercise['exercise_name'],
                    'planned_sets' => $exercise['planned_sets'] ?? null,
                    'planned_reps' => $exercise['planned_reps'] ?? null,
                    'planned_weight_kg' => $exercise['planned_weight_kg'] ?? null,
                    'planned_duration_seconds' => $exercise['planned_duration_seconds'] ?? null,
                    'position' => $position,
                    'status' => WorkoutPlanExercise::STATUS_PENDING,
                ]);
            }

            return $plan->load(['exercises.exerciseImage', 'exercises.performance.performedSets']);
        });
    }

    /**
     * Change ONE not-yet-done exercise's target and nothing else: no other exercise, no
     * title, notes, schedule link or status. This is how a confirmed, exactly-scoped
     * change is applied, so that confirming "bench to 45 kg" cannot also rewrite the day
     * the way replacing the whole plan does.
     *
     * @param  array{weight_kg?: float|null, sets?: int|null, reps?: int|null}  $changes  only the keys present are written
     */
    public function applyExerciseTarget(User $user, WorkoutPlanExercise $exercise, array $changes): WorkoutPlan
    {
        $plan = $this->assertOwnership($user, $exercise);

        $validated = Validator::make($changes, [
            'weight_kg' => 'nullable|numeric|min:0|max:500',
            'sets' => 'nullable|integer|min:0|max:50',
            'reps' => 'nullable|integer|min:0|max:200',
        ])->validate();

        if ($exercise->status !== WorkoutPlanExercise::STATUS_PENDING || $plan->hasRecordedPerformance()) {
            throw ValidationException::withMessages(['exercise' => 'This exercise is no longer pending, so its target can no longer be changed.']);
        }

        $columns = array_filter([
            'planned_weight_kg' => array_key_exists('weight_kg', $changes) ? $validated['weight_kg'] ?? null : null,
            'planned_sets' => array_key_exists('sets', $changes) ? $validated['sets'] ?? null : null,
            'planned_reps' => array_key_exists('reps', $changes) ? $validated['reps'] ?? null : null,
        ], fn ($value) => $value !== null);

        if ($columns !== []) {
            $exercise->update($columns);
        }

        return $plan->fresh(['exercises.exerciseImage', 'exercises.performance.performedSets']);
    }

    /**
     * Apply an APPROVED load change to one future exercise, atomically and only if nothing about
     * that row moved since the recommendation was issued.
     *
     * It is a single conditional UPDATE: it changes the load of exactly this row if, and only if,
     * the row is still this user's, still pending, still carrying the load the recommendation
     * started from and unmodified since (same revision), in a future plan that is not started or
     * completed. Of any number of concurrent attempts at most one changes a row; nothing else is
     * written: not the other exercises, not the plan's title, notes, schedule link or status, and
     * not any recorded performance or historical snapshot.
     */
    public function applyApprovedLoad(User $user, int $planId, int $exerciseId, string $slug, float $from, float $to, string $revision): bool
    {
        return DB::transaction(function () use ($user, $planId, $exerciseId, $slug, $from, $to, $revision) {
            // The plan's own state is read under a row lock, so a concurrent change to the same plan
            // (an exercise marked done, another approval) is either seen here or waits behind this.
            // (It is a separate read, not a subquery of the UPDATE below: MySQL does not allow an
            // UPDATE to select from the table it is updating.)
            $plan = WorkoutPlan::query()
                ->whereKey($planId)
                ->where('user_id', $user->id)
                ->whereIn('status', [WorkoutPlan::STATUS_PLANNED, WorkoutPlan::STATUS_IN_PROGRESS])
                ->whereDate('planned_date', '>=', $user->localToday())
                ->lockForUpdate()
                ->first();

            if ($plan === null || $plan->hasRecordedPerformance()) {
                return false;
            }

            $changed = WorkoutPlanExercise::query()
                ->whereKey($exerciseId)
                ->where('workout_plan_id', $planId)
                ->where('exercise_slug', $slug)
                ->where('status', WorkoutPlanExercise::STATUS_PENDING)
                ->where('planned_weight_kg', $from)
                ->where('updated_at', $revision)
                ->update(['planned_weight_kg' => $to]);

            if ($changed !== 1) {
                return false;
            }

            // Anything cached from the plan (the dashboard recommendation) must see the change.
            $plan->touch();

            return true;
        });
    }

    /**
     * Case-insensitive lookup, scoped to the user — used by the AI tool so the
     * model can reference an exercise by name as the user typed it in chat.
     */
    public function findExerciseByName(User $user, string $date, string $exerciseName): ?WorkoutPlanExercise
    {
        $plan = $this->forDate($user, $date);

        if (! $plan) {
            return null;
        }

        return $plan->exercises->first(
            fn (WorkoutPlanExercise $exercise) => strcasecmp($exercise->exercise_name, $exerciseName) === 0
        );
    }

    /**
     * Change one exercise's status. This is also the one-tap "done" path, so what
     * gets recorded depends on what the caller actually knows:
     *
     *  - numbers supplied (actual_*): recorded as `entered` sets;
     *  - completed with no numbers: `as_planned` — the plan's targets, assumed,
     *    which is weak evidence and never exposed as measured performance;
     *  - partial with no numbers: the exercise is recorded with no sets, since
     *    how much was done is unknown;
     *  - pending/skipped: any recorded performance is retracted.
     *
     * An existing `entered` record is never replaced by an assumption.
     */
    public function updateExerciseStatus(User $user, WorkoutPlanExercise $exercise, array $data): WorkoutPlan
    {
        $plan = $this->assertOwnership($user, $exercise);

        $validated = Validator::make($data, [
            'status' => 'required|string|in:'.implode(',', WorkoutPlanExercise::STATUSES),
            'actual_sets' => 'nullable|integer|min:0|max:50',
            'actual_reps' => 'nullable|integer|min:0|max:200',
            'actual_weight_kg' => 'nullable|numeric|min:0|max:500',
            'actual_duration_seconds' => 'nullable|integer|min:0|max:7200',
            'notes' => 'nullable|string|max:1000',
        ])->validate();

        DB::transaction(function () use ($user, $plan, $exercise, $validated) {
            $status = $validated['status'];
            $isTerminal = in_array($status, [WorkoutPlanExercise::STATUS_COMPLETED, WorkoutPlanExercise::STATUS_PARTIAL], true);

            $attributes = [
                'status' => $status,
                'notes' => $validated['notes'] ?? $exercise->notes,
                'completed_at' => $isTerminal ? now() : null,
            ];

            if ($isTerminal) {
                $attributes += $this->recordFromStatus($user, $plan, $exercise, $validated);
            } else {
                $this->performanceService->retract($plan, $exercise);

                // The derived summary describes performance that no longer exists.
                $attributes += [
                    'actual_sets' => null,
                    'actual_reps' => null,
                    'actual_weight_kg' => null,
                    'actual_duration_seconds' => null,
                ];
            }

            $exercise->update($attributes);

            $this->recomputeStatus($user, $plan->fresh());
        });

        return $plan->fresh(['exercises.exerciseImage', 'exercises.performance.performedSets']);
    }

    /** The owner chose to throw away the values set aside by an untick. Repeatable. */
    public function discardSetAsideValues(User $user, WorkoutPlanExercise $exercise): void
    {
        $plan = $this->assertOwnership($user, $exercise);

        if ($exercise->draft_performance === null) {
            return;
        }

        $exercise->forceFill(['draft_performance' => null])->save();
        $plan->touch();
    }

    /**
     * Explicit per-set entry: what the user really did, set by set.
     *
     * @param  array<int, array<string, mixed>>  $rawSets
     */
    public function recordPerformance(User $user, WorkoutPlanExercise $exercise, array $rawSets, ?string $notes = null): WorkoutPlan
    {
        $plan = $this->assertOwnership($user, $exercise);
        $sets = PerformanceSets::normalize($rawSets);
        $completed = count(array_filter($sets, fn ($set) => $set['completed']));

        if ($completed === 0) {
            throw ValidationException::withMessages([
                'sets' => 'Record at least one completed set, or skip the exercise instead.',
            ]);
        }

        DB::transaction(function () use ($user, $plan, $exercise, $sets, $completed, $notes) {
            $this->performanceService->store($user, $plan, $exercise, $sets, WorkoutExercise::RECORDED_ENTERED);
            // New numbers were entered on purpose: whatever was set aside is replaced by them.
            $exercise->forceFill(['draft_performance' => null])->save();

            // Fewer completed sets than planned means the exercise was only partly done.
            $isComplete = $completed === count($sets)
                && ($exercise->planned_sets === null || $completed >= $exercise->planned_sets);

            $exercise->update([
                'status' => $isComplete ? WorkoutPlanExercise::STATUS_COMPLETED : WorkoutPlanExercise::STATUS_PARTIAL,
                'notes' => $notes ?? $exercise->notes,
                'completed_at' => now(),
            ] + $this->actualSummary($sets));

            $this->recomputeStatus($user, $plan->fresh());
        });

        return $plan->fresh(['exercises.exerciseImage', 'exercises.performance.performedSets']);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed> plan-exercise columns to update alongside the status
     */
    private function recordFromStatus(User $user, WorkoutPlan $plan, WorkoutPlanExercise $exercise, array $validated): array
    {
        $given = PerformanceSets::expand(
            $validated['actual_sets'] ?? null,
            $validated['actual_reps'] ?? null,
            isset($validated['actual_weight_kg']) ? (float) $validated['actual_weight_kg'] : null,
            $validated['actual_duration_seconds'] ?? null,
            assumeOneSet: true,
        );

        if ($given !== []) {
            $this->performanceService->store($user, $plan, $exercise, $given, WorkoutExercise::RECORDED_ENTERED);
            $exercise->forceFill(['draft_performance' => null])->save();

            return $this->actualSummary($given);
        }

        $existing = $exercise->performance;

        // Re-tapping "done" must not overwrite numbers the user already entered.
        if ($existing && $existing->recorded_as === WorkoutExercise::RECORDED_ENTERED) {
            return [];
        }

        // Ticking again after an untick brings back what was entered, not the plan's target.
        if ($draft = $exercise->draft_performance) {
            $this->performanceService->store($user, $plan, $exercise, $draft['sets'], $draft['recorded_as']);
            $exercise->forceFill(['draft_performance' => null])->save();

            return $this->actualSummary($draft['sets']);
        }

        $assumed = $validated['status'] === WorkoutPlanExercise::STATUS_COMPLETED
            ? PerformanceSets::expand(
                $exercise->planned_sets,
                $exercise->planned_reps,
                $exercise->planned_weight_kg !== null ? (float) $exercise->planned_weight_kg : null,
                $exercise->planned_duration_seconds,
                assumeOneSet: true,
            )
            : [];

        $this->performanceService->store($user, $plan, $exercise, $assumed, WorkoutExercise::RECORDED_AS_PLANNED);

        // Assumed numbers are never written as the plan exercise's `actual_*`:
        // those columns are read back (including by the AI) as real performance.
        return [];
    }

    /**
     * The plan exercise's actual_* columns are only a summary derived from
     * entered sets — kept for backward compatibility, not a second source of truth.
     *
     * @param  array<int, array{reps: ?int, weight_kg: ?float, duration_seconds: ?int, completed: bool}>  $sets
     * @return array{actual_sets: ?int, actual_reps: ?int, actual_weight_kg: ?float, actual_duration_seconds: ?int}
     */
    private function actualSummary(array $sets): array
    {
        $summary = PerformanceSets::summarize($sets);

        return [
            'actual_sets' => $summary['sets'],
            'actual_reps' => $summary['reps'],
            'actual_weight_kg' => $summary['weight_kg'],
            'actual_duration_seconds' => $summary['duration_seconds'],
        ];
    }

    private function assertOwnership(User $user, WorkoutPlanExercise $exercise): WorkoutPlan
    {
        $plan = $exercise->workoutPlan;

        abort_unless($plan && $plan->user_id === $user->id, 403);

        return $plan;
    }

    /**
     * A workout behind this day was voided. An exercise that another valid workout still records keeps its
     * state. When the day has no valid completion left, its done and partly done exercises go back to pending
     * and the day is planned again; a deliberate skip stays a skip.
     *
     * @param  array<int, int>  $performedInVoided  plan exercise ids the voided workout recorded
     */
    public function reopenAfterVoid(User $user, WorkoutPlan $plan, array $performedInVoided): void
    {
        $exercises = $plan->exercises()->get();
        $remaining = WorkoutExercise::whereIn('workout_plan_exercise_id', $exercises->pluck('id'))->get()->keyBy('workout_plan_exercise_id');
        $done = [WorkoutPlanExercise::STATUS_COMPLETED, WorkoutPlanExercise::STATUS_PARTIAL];

        foreach ($exercises as $exercise) {
            $voidedOnly = ! $remaining->has($exercise->id)
                && (in_array($exercise->id, $performedInVoided, true) || ($remaining->isEmpty() && in_array($exercise->status, $done, true)));

            if ($voidedOnly && $exercise->status !== WorkoutPlanExercise::STATUS_SKIPPED) {
                $exercise->update([
                    'status' => WorkoutPlanExercise::STATUS_PENDING,
                    'completed_at' => null,
                    'actual_sets' => null,
                    'actual_reps' => null,
                    'actual_weight_kg' => null,
                    'actual_duration_seconds' => null,
                ]);
            }
        }

        $plan->update(['workout_session_id' => $remaining->first()?->workout_session_id]);
        $plan = $plan->fresh('exercises');

        if ($plan->workout_session_id !== null) {
            $this->recomputeStatus($user, $plan);

            return;
        }

        $allSkipped = $plan->exercises->isNotEmpty()
            && $plan->exercises->every(fn (WorkoutPlanExercise $e) => $e->status === WorkoutPlanExercise::STATUS_SKIPPED);

        $plan->update(['status' => $allSkipped ? WorkoutPlan::STATUS_SKIPPED : WorkoutPlan::STATUS_PLANNED]);
    }

    /**
     * A removed workout is being put back (after RecordCorrectionService checked nothing has moved on). Each
     * exercise it recorded takes back what it said before the removal; without that memory, it follows from
     * what was performed.
     *
     * @param  array<int|string, array<string, mixed>>  $before  plan exercise id => its state before the removal
     * @param  \Illuminate\Support\Collection<int, WorkoutExercise>  $performed  keyed by plan exercise id
     */
    public function restoreDay(User $user, WorkoutPlan $plan, WorkoutSession $session, array $before, $performed): void
    {
        foreach ($plan->exercises()->get() as $exercise) {
            if (! $performed->has($exercise->id)) {
                continue;
            }

            $exercise->update($before[$exercise->id] ?? [
                'status' => $performed[$exercise->id]->performedSets()->exists() ? WorkoutPlanExercise::STATUS_COMPLETED : WorkoutPlanExercise::STATUS_PARTIAL,
                'completed_at' => $session->created_at,
            ]);
        }

        $plan->update(['workout_session_id' => $session->id]);
        $this->recomputeStatus($user, $plan->fresh('exercises'));
    }

    /**
     * Derive the plan's overall status from its exercises' statuses and keep the
     * mirrored activity log in step with it (see ExercisePerformanceService).
     * Plans with no exercises (e.g. a sport-type plan) are left untouched; their
     * status is set directly by the caller instead.
     */
    private function recomputeStatus(User $user, WorkoutPlan $plan): void
    {
        $plan->loadMissing('exercises');
        $exercises = $plan->exercises;

        if ($exercises->isEmpty()) {
            return;
        }

        $statuses = $exercises->pluck('status');

        $status = match (true) {
            $statuses->every(fn ($s) => $s === WorkoutPlanExercise::STATUS_PENDING) => WorkoutPlan::STATUS_PLANNED,
            $statuses->every(fn ($s) => $s === WorkoutPlanExercise::STATUS_COMPLETED) => WorkoutPlan::STATUS_COMPLETED,
            $statuses->every(fn ($s) => $s === WorkoutPlanExercise::STATUS_SKIPPED) => WorkoutPlan::STATUS_SKIPPED,
            $statuses->contains(WorkoutPlanExercise::STATUS_PENDING) => WorkoutPlan::STATUS_IN_PROGRESS,
            default => WorkoutPlan::STATUS_PARTIAL,
        };

        $plan->update(['status' => $status]);

        $this->performanceService->syncMirror($user, $plan);
    }
}
