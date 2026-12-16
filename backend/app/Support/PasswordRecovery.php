<?php

namespace App\Support;

/** Whether password recovery can honestly be offered right now. */
final class PasswordRecovery
{
    /** Mailers that never deliver. A reset link sent through one of them would only land in a log or a memory array. */
    private const NON_DELIVERING = ['log', 'array'];

    public static function available(): bool
    {
        if (! config('auth.recovery.enabled')) {
            return false;
        }

        // In production the `log` mailer would write the reset link into the application log.
        return ! (app()->isProduction() && in_array(config('mail.default'), self::NON_DELIVERING, true));
    }
}
