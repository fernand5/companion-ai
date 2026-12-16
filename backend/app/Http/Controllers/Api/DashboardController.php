<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActivityLogResource;
use App\Http\Resources\FitnessProfileResource;
use App\Services\Ai\AiCoachService;
use App\Services\Ai\AiEligibility;
use App\Services\Ai\AiNotPermittedException;
use App\Services\Ai\AiProviderException;
use App\Services\Fitness\ActivityService;
use App\Services\Fitness\ProgressService;
use App\Services\Fitness\ScheduleService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        private readonly ActivityService $activityService,
        private readonly ScheduleService $scheduleService,
        private readonly ProgressService $progressService,
        private readonly AiCoachService $coachService,
        private readonly AiEligibility $eligibility,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();

        $recommendation = null;
        $recommendationUnavailableReason = config('ai.api_key') ? null : 'not_configured';

        // A brand-new account that has neither answered the setup nor chosen to skip it gets no recommendation written
        // from an empty profile: the page offers the setup instead.
        $awaitingSetup = in_array($user->onboarding_status, ['pending', 'in_progress'], true) && blank($user->fitnessProfile?->fitness_level);

        $access = $this->eligibility->for($user);

        if ($awaitingSetup) {
            $recommendationUnavailableReason = 'onboarding_pending';
        } elseif (! $access->allowed()) {
            // Said before anything about the provider's configuration: for this account the answer is "not allowed".
            $recommendationUnavailableReason = 'account_'.$access->value;
        } elseif (config('ai.api_key')) {
            try {
                $recommendation = $this->coachService->dashboardRecommendation($user);
            } catch (AiProviderException $e) {
                $recommendationUnavailableReason = $e->userFacingReason();
            } catch (AiNotPermittedException $e) {
                // Not an error: this account is not allowed the AI coach, and the page says why.
                $recommendationUnavailableReason = 'account_'.$e->access->value;
            }
        }

        return response()->json([
            'profile' => $user->fitnessProfile ? new FitnessProfileResource($user->fitnessProfile) : null,
            'today_activity' => ActivityLogResource::collection($this->activityService->today($user)),
            'upcoming_schedule' => $this->scheduleService->upcoming($user, 3)->map(fn (array $o) => [
                'date' => $o['date'],
                'activity_type' => $o['schedule']->activity_type,
                'start_time' => substr((string) $o['schedule']->start_time, 0, 5),
                'intensity' => $o['schedule']->intensity,
            ])->values(),
            'progress' => $this->progressService->summary($user),
            'coach_recommendation' => $recommendation,
            'coach_recommendation_unavailable_reason' => $recommendationUnavailableReason,
        ]);
    }
}
