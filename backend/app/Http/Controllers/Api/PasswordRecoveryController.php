<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Support\ApiMessages;
use App\Support\OpsLog;
use App\Support\PasswordRecovery;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Forgotten-password flow on Laravel's own broker (hashed, expiring, single-use tokens in `password_reset_tokens`).
 *
 * Asking for a link answers the same thing whether the account exists, was throttled, or the mail was sent: the
 * work (looking the account up, creating the token, sending the email) happens after the response is delivered, so
 * the answer and its timing cannot be used to find out who has an account. The only different answer is "not
 * available", which depends on how the service is configured and never on the email asked about.
 */
class PasswordRecoveryController extends Controller
{
    public function forgot(ForgotPasswordRequest $request)
    {
        if (! PasswordRecovery::available()) {
            return response()->json([
                'message' => ApiMessages::recoveryUnavailable(),
                'code' => 'password_recovery_unavailable',
            ], 503);
        }

        $email = Str::lower(trim($request->string('email')->toString()));
        $tag = OpsLog::tag($email);
        $perHour = (int) config('auth.recovery.emails_per_hour');

        // Silent: a capped account gets the same answer, it just receives nothing more this hour.
        $allowed = RateLimiter::attempt('reset-mail:'.$tag, $perHour, fn () => true, 3600);

        if ($allowed) {
            dispatch(function () use ($email, $tag) {
                try {
                    Password::sendResetLink(['email' => $email]);
                } catch (Throwable $e) {
                    // Only the class: a transport message could echo an address or a header.
                    OpsLog::event('password_reset.mail_failed', ['account' => $tag, 'error' => $e::class], 'error');
                }
            })->afterResponse();
        }

        OpsLog::event('password_reset.requested', ['account' => $tag, 'client' => OpsLog::clientTag($request), 'accepted' => $allowed]);

        return response()->json([
            'message' => ApiMessages::recoverySent((int) config('auth.passwords.users.expire')),
        ], 202);
    }

    public function reset(ResetPasswordRequest $request)
    {
        $email = Str::lower(trim($request->string('email')->toString()));
        $tag = OpsLog::tag($email);

        // An unknown account costs the same hash check as a known one with a wrong token.
        if (! User::where('email', $email)->exists()) {
            Hash::check($request->string('token')->toString(), Hash::make('x'));
        }

        $status = Password::reset(
            ['email' => $email, 'token' => $request->string('token')->toString(), 'password' => $request->string('password')->toString(), 'password_confirmation' => $request->string('password_confirmation')->toString()],
            function (User $user, string $password) {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();

                // Whoever held the old password (or a stolen token) is signed out everywhere.
                $user->tokens()->delete();

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            OpsLog::event('password_reset.failed', ['account' => $tag, 'client' => OpsLog::clientTag($request)], 'warning');

            // The same answer for an unknown email, a wrong token, a used token and an expired one.
            return response()->json([
                'message' => ApiMessages::recoveryInvalidToken(),
                'code' => 'invalid_reset_token',
            ], 422);
        }

        OpsLog::event('password_reset.completed', ['account' => $tag]);

        return response()->json(['message' => ApiMessages::recoveryDone()]);
    }
}
