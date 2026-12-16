<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Account\AccountEraser;
use App\Support\ApiMessages;
use App\Support\OpsLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    /**
     * Deletes the signed-in account, and only that one: there is no id in the request. It needs the current password
     * (the "recent authentication") and an explicit confirmation flag, and it is off unless the operator enabled it.
     * A restricted account (a supervised child, D-12) can never delete itself: that is the parent's decision.
     */
    public function destroy(Request $request, AccountEraser $eraser)
    {
        $user = $request->user();

        if (! config('account.deletion_enabled')) {
            return response()->json(['message' => ApiMessages::deletionUnavailable(), 'code' => 'account_deletion_unavailable'], 503);
        }

        if ($user->ageStatus?->isRestricted()) {
            OpsLog::event('account.deletion_refused', ['user_id' => $user->id, 'reason' => 'restricted'], 'warning');

            return response()->json(['message' => ApiMessages::deletionRestricted(), 'code' => 'account_deletion_restricted'], 403);
        }

        $data = $request->validate([
            'password' => ['required', 'string'],
            'confirm' => ['required', 'accepted'],
        ]);

        if (! Hash::check($data['password'], $user->password)) {
            OpsLog::event('account.deletion_refused', ['user_id' => $user->id, 'reason' => 'wrong_password'], 'warning');

            throw ValidationException::withMessages(['password' => [ApiMessages::wrongPassword()]]);
        }

        $eraser->erase($user);

        return response()->json(['message' => ApiMessages::accountDeleted()]);
    }
}
