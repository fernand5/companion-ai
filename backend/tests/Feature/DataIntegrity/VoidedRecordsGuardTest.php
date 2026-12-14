<?php

namespace Tests\Feature\DataIntegrity;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The model scope does not reach a join or the query builder. Any query that reaches the training tables
 * that way must filter `voided_at` itself; this fails when a new one forgets.
 */
class VoidedRecordsGuardTest extends TestCase
{
    /** Runs once, inside a migration that is older than the column. */
    private const EXEMPT = ['Support/LegacyPerformanceBackfill.php'];

    public function test_every_join_or_query_builder_read_of_training_records_filters_voided_ones(): void
    {
        $offenders = [];

        foreach (File::allFiles(app_path()) as $file) {
            if (in_array($file->getRelativePathname(), self::EXEMPT, true)) {
                continue;
            }

            foreach (explode(';', $file->getContents()) as $statement) {
                $reaches = preg_match("/(join|leftJoin|DB::table|->from)\\(\\s*'(workout_sessions|activity_logs)'/", $statement) === 1;

                // A query that STARTS from WorkoutExercise carries that model's scope, which drops the exercises
                // of voided sessions, so its join to the sessions needs no filter of its own.
                $covered = str_contains($statement, 'voided_at')
                    || (str_contains($statement, 'WorkoutExercise::query()') && ! str_contains($statement, "'activity_logs'"));

                if ($reaches && ! $covered) {
                    $offenders[] = $file->getRelativePathname();
                }
            }
        }

        $this->assertSame([], $offenders);
    }
}
