<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\OpsLog;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What an uptime check should poll: can the application reach its database, and has the schema been migrated?
 *
 * `/up` (the framework's own) only says the process is alive, which Render uses to decide whether to route traffic.
 * This one answers the question an operator actually cares about. It is public and returns nothing but those two words
 * per check: no version, no host, no table names, no error text.
 */
class HealthController extends Controller
{
    public function show()
    {
        $database = $this->databaseIsUp();
        $migrations = $database ? $this->migrationState() : 'unknown';

        $status = match (true) {
            ! $database => 'down',
            $migrations !== 'ok' => 'degraded',
            default => 'ok',
        };

        if ($status !== 'ok') {
            OpsLog::event('health.'.$status, ['database' => $database ? 'ok' : 'fail', 'migrations' => $migrations], 'error');
        }

        return response()->json([
            'status' => $status,
            'checks' => ['database' => $database ? 'ok' : 'fail', 'migrations' => $migrations],
        ], $status === 'ok' ? 200 : 503);
    }

    private function databaseIsUp(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (Throwable $e) {
            // The class only: a driver message carries the host and user name.
            OpsLog::event('health.database_unreachable', ['error' => $e::class], 'error');

            return false;
        }
    }

    /** `ok` when every migration file has run, `pending` when some have not, `unknown` when that cannot be told. */
    private function migrationState(): string
    {
        try {
            $migrator = app('migrator');
            $files = array_keys($migrator->getMigrationFiles([database_path('migrations')]));
            $ran = $migrator->getRepository()->getRan();

            return array_diff($files, $ran) === [] ? 'ok' : 'pending';
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
