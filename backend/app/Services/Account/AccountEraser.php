<?php

namespace App\Services\Account;

use App\Models\User;
use App\Support\OpsLog;
use Illuminate\Support\Facades\DB;

/**
 * Permanently removes ONE account and everything it owns. This is account deletion, not voiding: a voided workout is
 * kept and can be restored; nothing here can be restored except from a backup.
 *
 * Scope is the account's own id and nothing else. What goes:
 *  - the user row, and through the database's cascading foreign keys every table that belongs to it: fitness profile,
 *    schedule, plans and their exercises, workout sessions with exercises and sets (voided ones too), activities,
 *    recovery check-ins, weekly summaries, progression dismissals, conversations with their messages, memories,
 *    consents and the age standing;
 *  - every API token, so no session survives;
 *  - any pending password-reset token for the email address;
 *  - rows in the session table (unused by the API, cleaned for completeness);
 *  - the cached dashboard recommendation written about this account (database cache only; other stores expire it).
 *
 * What stays: shared exercise demonstration images (global to an exercise name, never per person); the operational
 * log lines (ids only, no content); encrypted backups until they expire (an operator policy, see the B3 spec).
 */
class AccountEraser
{
    public function erase(User $user): void
    {
        $id = $user->id;
        $email = $user->email;

        DB::transaction(function () use ($user, $id, $email) {
            $user->tokens()->delete();
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            DB::table('sessions')->where('user_id', $id)->delete();
            $this->forgetCachedRecords($id);

            // Foreign keys cascade from here. An explicit delete of each table would have to be kept in step with every
            // new table; the cascade cannot forget one, and a test enumerates every table with a user_id column.
            $user->delete();
        });

        OpsLog::event('account.deleted', ['user_id' => $id], 'warning');
    }

    private function forgetCachedRecords(int $id): void
    {
        if (config('cache.default') !== 'database') {
            return;
        }

        $store = config('cache.stores.database');
        $prefix = (string) config('cache.prefix');

        DB::connection($store['connection'] ?? null)->table($store['table'])
            ->where('key', 'like', $prefix.'dashboard_recommendation:'.$id.':%')
            ->delete();
    }
}
