<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\AccountAgeStatus;
use App\Support\ApiMessages;
use App\Support\OpsLog;
use Illuminate\Http\Request;

/**
 * An existing account that never said how old its owner is confirms it. Available ONLY when the operator has switched
 * it on (OD-20): otherwise the operator confirms adults by command, so an account that belongs to a child cannot just
 * tick a box. A restricted account can never use it.
 */
class AgeConfirmationController extends Controller
{
    public function store(Request $request)
    {
        $user = $request->user();

        if ($user->ageStatus !== null || ! config('ai.self_attestation_for_existing')) {
            return response()->json(['message' => ApiMessages::ageConfirmationUnavailable(), 'code' => 'age_confirmation_unavailable'], 403);
        }

        $data = $request->validate([
            'adult_confirmation' => ['required', 'accepted'],
            'birth_year' => ['required', 'integer', 'min:1900', 'max:'.(now()->year - 18)],
        ]);

        $user->ageStatus()->create([
            'status' => AccountAgeStatus::ADULT,
            'birth_year' => $data['birth_year'],
            'source' => AccountAgeStatus::SOURCE_SELF,
            'confirmed_at' => now(),
        ]);

        OpsLog::event('account.age_self_attested', ['user_id' => $user->id]);

        return new UserResource($user->refresh());
    }
}
