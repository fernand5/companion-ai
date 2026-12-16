<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Support\ApiMessages;
use Illuminate\Http\Request;

/**
 * The state of the guided setup. The answers themselves are saved through the existing profile endpoint as the person
 * goes, so nothing is asked twice and nothing is lost when they leave; this only records where they are.
 *
 *  pending -> in_progress -> completed | skipped   (skipped can be resumed; completed stays completed when edited)
 */
class OnboardingController extends Controller
{
    private const LAST_STEP = 8;

    public function progress(Request $request)
    {
        $data = $request->validate(['step' => ['required', 'integer', 'min:0', 'max:'.self::LAST_STEP]]);
        $user = $request->user();

        // Editing after completion changes the answers, never the fact that setup was done.
        if ($user->onboarding_status !== 'completed') {
            $user->forceFill(['onboarding_status' => 'in_progress', 'onboarding_step' => $data['step']])->save();
        }

        return new UserResource($user->refresh());
    }

    public function complete(Request $request)
    {
        $user = $request->user();
        $profile = $user->fitnessProfile()->first();

        $missing = array_keys(array_filter([
            'fitness_level' => blank($profile?->fitness_level),
            'primary_goal' => blank($profile?->primary_goal),
            // "None" and "prefer not to say" are answers; an empty list or no list is not.
            'limitations' => blank($profile?->limitations),
        ]));

        if ($missing !== []) {
            return response()->json(['message' => ApiMessages::onboardingIncomplete(), 'code' => 'onboarding_incomplete', 'missing' => $missing], 422);
        }

        $user->forceFill(['onboarding_status' => 'completed', 'onboarding_step' => 0])->save();

        return new UserResource($user->refresh());
    }

    public function skip(Request $request)
    {
        $user = $request->user();

        if ($user->onboarding_status !== 'completed') {
            $user->forceFill(['onboarding_status' => 'skipped'])->save();
        }

        return new UserResource($user->refresh());
    }
}
