<?php

namespace App\Console\Commands;

use App\Models\AccountAgeStatus as Status;
use App\Models\User;
use App\Support\OpsLog;
use Illuminate\Console\Command;

/**
 * The operator's way to say how old an account's owner is. Nothing else can set a restriction or clear one.
 *
 *   php artisan accounts:age-status 12 supervised_child
 *   php artisan accounts:age-status 7 adult
 *
 * Takes the account's numeric id (not its email, so no personal data lands in shell history). It never deletes,
 * disables, converts or edits the account or its records: it only records the standing the AI gate reads.
 */
class AccountAgeStatus extends Command
{
    protected $signature = 'accounts:age-status {user : numeric account id} {status : adult|minor|supervised_child|clear}
                            {--lift-restriction : required to change a restricted account to adult or clear it}';

    protected $description = 'Record whether an account belongs to an adult or is restricted (no AI), by account id';

    public function handle(): int
    {
        $user = User::find($this->argument('user'));

        if ($user === null) {
            $this->error('No such account.');

            return self::FAILURE;
        }

        $status = (string) $this->argument('status');

        if (! in_array($status, ['adult', 'minor', 'supervised_child', 'clear'], true)) {
            $this->error('Status must be adult, minor, supervised_child or clear.');

            return self::INVALID;
        }

        $current = $user->ageStatus;

        if ($current?->isRestricted() && in_array($status, ['adult', 'clear'], true) && ! $this->option('lift-restriction')) {
            $this->error('This account is restricted. Re-run with --lift-restriction if you are sure.');

            return self::FAILURE;
        }

        if ($status === 'clear') {
            $current?->delete();
        } else {
            $user->ageStatus()->updateOrCreate([], [
                'status' => $status,
                'birth_year' => $status === 'adult' ? $current?->birth_year : null,
                'source' => Status::SOURCE_OPERATOR,
                'confirmed_at' => now(),
            ]);
        }

        OpsLog::event('account.age_status_set', ['user_id' => $user->id, 'from' => $current?->status ?? 'none', 'to' => $status, 'by' => 'operator']);
        $this->info("Account {$user->id}: ".($current?->status ?? 'none')." -> {$status}");

        return self::SUCCESS;
    }
}
