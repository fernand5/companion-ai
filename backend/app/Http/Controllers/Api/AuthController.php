<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\UpdateLocaleRequest;
use App\Http\Resources\UserResource;
use App\Models\AccountAgeStatus;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\Legal\ConsentService;
use App\Support\ApiMessages;
use App\Support\AppLocale;
use App\Support\OpsLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(RegisterRequest $request, ConsentService $consents)
    {
        $locale = AppLocale::fromSupplied($request->input('locale')) ?? AppLocale::DEFAULT;

        $user = DB::transaction(function () use ($request, $locale, $consents) {
            $user = User::create([
                'name' => $request->string('name'),
                'email' => $request->string('email'),
                'password' => Hash::make($request->string('password')),
                'timezone' => $request->string('timezone')->toString() ?: null,
                'locale' => $locale->value,
                // A new account starts with onboarding to do. Existing accounts are never put through it.
                'onboarding_status' => 'pending',
            ]);

            $user->ageStatus()->create([
                'status' => AccountAgeStatus::ADULT,
                'birth_year' => $request->integer('birth_year'),
                'source' => AccountAgeStatus::SOURCE_REGISTRATION,
                'confirmed_at' => now(),
            ]);

            $consents->accept($user, array_keys((array) $request->input('accepted_documents')), $locale, UserConsent::SOURCE_REGISTRATION);

            return $user;
        });

        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'user' => new UserResource($user),
            'token' => $token,
        ], 201);
    }

    public function login(LoginRequest $request)
    {
        $user = User::where('email', $request->string('email'))->first();

        // An unknown email is checked against a throwaway hash so it costs the same time as a wrong password:
        // the response (and its timing) does not say whether the account exists.
        $hash = $user?->password ?? self::dummyHash();

        if (! Hash::check($request->string('password'), $hash) || ! $user) {
            OpsLog::event('auth.login_failed', [
                'account' => OpsLog::tag($request->string('email')->toString()),
                'client' => OpsLog::clientTag($request),
            ], 'warning');

            throw ValidationException::withMessages([
                'email' => [ApiMessages::loginFailed()],
            ]);
        }

        // Refreshed on every login (not just captured once at registration)
        // so a user who travels or whose browser was previously misdetected
        // self-corrects the next time they sign in.
        if ($request->filled('timezone')) {
            $user->update(['timezone' => $request->string('timezone')->toString()]);
        }

        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'user' => new UserResource($user),
            'token' => $token,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => ApiMessages::loggedOut()]);
    }

    public function me(Request $request)
    {
        return new UserResource($request->user());
    }

    /**
     * Saves the language the user reads the application in. It lives on the user, not on the fitness
     * profile, so it works before a profile exists. It changes wording only; nothing here touches
     * the plan, the profile or the coaching voice. Login deliberately never writes it: a language
     * picked on the sign-in screen must not replace the one the account already has.
     */
    public function updateLocale(UpdateLocaleRequest $request)
    {
        $user = $request->user();
        $user->update(['locale' => $request->validated('locale')]);

        return new UserResource($user->refresh());
    }

    /** A valid bcrypt-style hash of nothing in particular, made once per process with the configured cost. */
    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(bin2hex(random_bytes(8)));
    }
}
