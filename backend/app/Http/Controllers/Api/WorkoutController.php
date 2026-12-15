<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreWorkoutSessionRequest;
use App\Http\Resources\ActivityLogResource;
use App\Http\Resources\WorkoutSessionResource;
use App\Services\Fitness\RecordCorrectionService;
use App\Services\Fitness\WorkoutService;
use Illuminate\Http\Request;

class WorkoutController extends Controller
{
    public function __construct(
        private readonly WorkoutService $workoutService,
        private readonly RecordCorrectionService $corrections,
    ) {}

    public function index(Request $request)
    {
        $days = (int) $request->query('days', 30);

        return WorkoutSessionResource::collection($this->workoutService->recent($request->user(), $days));
    }

    public function store(StoreWorkoutSessionRequest $request)
    {
        $session = $this->workoutService->log($request->user(), $request->validated());

        return new WorkoutSessionResource($session);
    }

    /** Workouts that still count but are missing from History, for the owner to review. */
    public function unlisted(Request $request)
    {
        return WorkoutSessionResource::collection($this->corrections->unlisted($request->user()));
    }

    public function listAgain(Request $request, int $session)
    {
        return new ActivityLogResource($this->corrections->listAgain($request->user(), $session));
    }

    public function destroy(Request $request, int $session)
    {
        $this->corrections->voidSession($request->user(), $session);

        return response()->json(null, 204);
    }

    /** The owner's removed workouts, for review. They are part of no figure anywhere. */
    public function removed(Request $request)
    {
        return WorkoutSessionResource::collection($this->corrections->removed($request->user()));
    }

    public function restore(Request $request, int $session)
    {
        $this->corrections->restoreSession($request->user(), $session);

        return response()->json(null, 204);
    }
}
