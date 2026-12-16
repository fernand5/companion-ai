<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreActivityLogRequest;
use App\Http\Requests\UpdateActivityLogRequest;
use App\Http\Resources\ActivityLogResource;
use App\Models\ActivityLog;
use App\Services\Fitness\ActivityService;
use App\Services\Fitness\RecordCorrectionService;
use Illuminate\Http\Request;

class ActivityController extends Controller
{
    public function __construct(
        private readonly ActivityService $activityService,
        private readonly RecordCorrectionService $corrections,
    ) {}

    public function index(Request $request)
    {
        $logs = $this->activityService->history(
            $request->user(),
            $request->query('start_date'),
            $request->query('end_date'),
            $request->query('type'),
        );

        return ActivityLogResource::collection($logs);
    }

    public function store(StoreActivityLogRequest $request)
    {
        $log = $this->activityService->log($request->user(), $request->validated());

        return new ActivityLogResource($log);
    }

    public function show(Request $request, ActivityLog $activity)
    {
        abort_unless($activity->user_id === $request->user()->id, 403);

        return new ActivityLogResource($activity);
    }

    public function update(UpdateActivityLogRequest $request, ActivityLog $activity)
    {
        abort_unless($activity->user_id === $request->user()->id, 403);

        return new ActivityLogResource($this->corrections->update($request->user(), $activity, $request->validated()));
    }

    /** Removes the entry by voiding it. The id is resolved by the service so that repeating the request succeeds. */
    public function destroy(Request $request, int $activity)
    {
        $this->corrections->voidActivity($request->user(), $activity);

        return response()->json(null, 204);
    }
}
