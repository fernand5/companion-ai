<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Structured operational and security events, one line each, for the operator to read and to alert on.
 *
 * Every line carries the request id (shared by AssignRequestId), an `event` name and a few identifiers that are
 * safe to keep: a user id, a route name, a status. It never carries a password, a token, an API key, a prompt, a
 * message, or a health record. A person is identified by an HMAC of their email or address under the application
 * key, shortened: enough to see "the same account failed 20 times", useless to anyone who only has the log.
 */
final class OpsLog
{
    public static function event(string $event, array $context = [], string $level = 'info'): void
    {
        Log::log($level, $event, ['event' => $event] + self::clean($context));
    }

    /** A stable, non-reversible tag for an email address or a network address. */
    public static function tag(?string $value): string
    {
        $value = Str::lower(trim((string) $value));

        return $value === '' ? 'none' : substr(hash_hmac('sha256', $value, (string) config('app.key')), 0, 12);
    }

    public static function clientTag(Request $request): string
    {
        return self::tag($request->ip());
    }

    /** Context values must be scalars; anything else is dropped rather than risk writing a record into a log. */
    private static function clean(array $context): array
    {
        return array_filter($context, fn ($v) => is_scalar($v) || $v === null);
    }
}
