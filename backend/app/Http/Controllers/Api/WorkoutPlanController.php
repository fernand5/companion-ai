<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RecordExercisePerformanceRequest;
use App\Http\Requests\StoreWorkoutPlanRequest;
use App\Http\Requests\UpdateWorkoutPlanExerciseRequest;
use App\Http\Resources\WorkoutPlanResource;
use App\Models\WorkoutPlan;
use App\Models\WorkoutPlanExercise;
use App\Services\Fitness\WorkoutPlanService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class WorkoutPlanController extends Controller
{
    public function __construct(private readonly WorkoutPlanService $workoutPlanService) {}

    public function index(Request $request)
    {
        $today = $request->user()->localToday();

        if ($request->filled('from') || $request->filled('to')) {
            $plans = $this->workoutPlanService->forRange(
                $request->user(),
                $request->query('from', Carbon::parse($today)->subDays(6)->toDateString()),
                $request->query('to', $today),
            );

            return WorkoutPlanResource::collection($plans);
        }

        $date = $request->query('date', $today);
        $plan = $this->workoutPlanService->forDate($request->user(), $date);

        return $plan ? new WorkoutPlanResource($plan) : response()->noContent();
    }

    public function store(StoreWorkoutPlanRequest $request)
    {
        $plan = $this->workoutPlanService->createOrReplace($request->user(), [
            ...$request->validated(),
            'source' => $request->validated('source') ?? WorkoutPlan::SOURCE_MANUAL,
        ], replaceExisting: true); // the user's own plan form: saving it for a day is the request to replace that day

        return new WorkoutPlanResource($plan);
    }

    public function updateExercise(UpdateWorkoutPlanExerciseRequest $request, WorkoutPlan $plan, WorkoutPlanExercise $exercise)
    {
        abort_unless($plan->user_id === $request->user()->id, 403);
        abort_unless($exercise->workout_plan_id === $plan->id, 404);

        $this->workoutPlanService->updateExerciseStatus($request->user(), $exercise, $request->validated());

        return new WorkoutPlanResource($plan->fresh(['exercises.exerciseImage', 'exercises.performance.performedSets']));
    }

    /**
     * Record what the user actually did, set by set. The plan itself is not
     * modified; the performance is stored separately and compared against it.
     */
    public function recordPerformance(RecordExercisePerformanceRequest $request, WorkoutPlan $plan, WorkoutPlanExercise $exercise)
    {
        abort_unless($plan->user_id === $request->user()->id, 403);
        abort_unless($exercise->workout_plan_id === $plan->id, 404);

        $updated = $this->workoutPlanService->recordPerformance(
            $request->user(),
            $exercise,
            $request->validated('sets'),
            $request->validated('notes'),
        );

        return new WorkoutPlanResource($updated);
    }

    public function discardDraft(Request $request, WorkoutPlan $plan, WorkoutPlanExercise $exercise)
    {
        abort_unless($plan->user_id === $request->user()->id, 403);
        abort_unless($exercise->workout_plan_id === $plan->id, 404);

        $this->workoutPlanService->discardSetAsideValues($request->user(), $exercise);

        return response()->json(null, 204);
    }
}
