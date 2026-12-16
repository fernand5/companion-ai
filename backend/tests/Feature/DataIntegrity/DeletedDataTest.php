<?php

namespace Tests\Feature\DataIntegrity;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Ai\Authorization\PlanLoadGuard;
use App\Services\Fitness\PerformanceContext;
use App\Services\Fitness\Progression\ProgressionDecision;
use App\Services\Fitness\Progression\ProgressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/** What a user removes or corrects must stop affecting anything the application works out. */
class DeletedDataTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    private function logBench(float $kg, int $daysAgo = 1, int $reps = 5): void
    {
        $this->postJson('/api/workouts', [
            'logged_date' => $this->user->localNow()->subDays($daysAgo)->toDateString(),
            'exercises' => [['exercise_name' => 'Bench Press', 'sets' => 3, 'reps' => $reps, 'weight_kg' => $kg]],
        ])->assertSuccessful();
    }

    /** Remove the newest workout the way the History screen does. */
    private function removeNewestWorkout(): void
    {
        $log = ActivityLog::where('user_id', $this->user->id)->whereNotNull('workout_session_id')->latest('id')->firstOrFail();

        $this->deleteJson("/api/activity/{$log->id}")->assertNoContent();
    }

    #[Group('voiding-writes')]
    public function test_a_removed_workout_leaves_the_workout_list_and_exercise_history(): void
    {
        $this->logBench(200);
        $this->removeNewestWorkout();

        $this->assertCount(0, $this->getJson('/api/workouts?days=30')->assertOk()->json());
        $this->assertCount(0, $this->getJson('/api/exercises/bench-press/history')->assertOk()->json('sessions'));
    }

    #[Group('voiding-writes')]
    public function test_a_removed_workout_leaves_the_coachs_performance_context(): void
    {
        $this->logBench(200);
        $this->removeNewestWorkout();

        $this->assertSame('', app(PerformanceContext::class)->render($this->user));
    }

    #[Group('voiding-writes')]
    public function test_a_removed_workout_no_longer_feeds_progression(): void
    {
        foreach ([9, 6, 3] as $daysAgo) {
            $this->logBench(40, $daysAgo);
        }
        $before = app(ProgressionService::class)->recommendFor($this->user, 'Bench Press');
        $this->assertNotEmpty($before->supportingSessions, 'the sessions are evidence while they stand');

        $this->removeNewestWorkout();
        $this->removeNewestWorkout();
        $this->removeNewestWorkout();

        $after = app(ProgressionService::class)->recommendFor($this->user, 'Bench Press');

        $this->assertSame(ProgressionDecision::InsufficientData, $after->decision);
        $this->assertSame([], $after->supportingSessions);
    }

    #[Group('voiding-writes')]
    public function test_a_mistyped_load_that_was_removed_cannot_justify_a_planned_weight(): void
    {
        $this->logBench(200);
        $this->removeNewestWorkout();

        $result = app(PlanLoadGuard::class)->withoutUnbaselinedLoads($this->user, 'create_workout_plan', [
            'planned_date' => $this->user->localToday(),
            'exercises' => [['exercise_name' => 'Bench Press', 'planned_sets' => 3, 'planned_reps' => 5, 'planned_weight_kg' => 200]],
        ], false, []);

        $this->assertNull($result['arguments']['exercises'][0]['planned_weight_kg'] ?? null);
    }

    #[Group('voiding-writes')]
    public function test_removing_the_latest_weight_restores_the_previous_one(): void
    {
        $this->user->fitnessProfile()->create([]);
        $this->postJson('/api/weight', ['weight_kg' => 80, 'logged_date' => $this->user->localNow()->subDays(2)->toDateString()])->assertSuccessful();
        $typo = $this->postJson('/api/weight', ['weight_kg' => 180])->assertSuccessful()->json('id');

        $this->deleteJson("/api/activity/{$typo}")->assertNoContent();

        $this->assertSame(80.0, (float) $this->user->fitnessProfile()->first()->weight_kg);
    }

    public function test_correcting_the_latest_weight_updates_the_profile(): void
    {
        $this->user->fitnessProfile()->create([]);
        $id = $this->postJson('/api/weight', ['weight_kg' => 180])->assertSuccessful()->json('id');

        $this->putJson("/api/activity/{$id}", ['metadata' => ['weight_kg' => 81]])->assertOk();

        $this->assertSame(81.0, (float) $this->user->fitnessProfile()->first()->weight_kg);
    }

    public function test_an_invalid_corrected_weight_is_refused(): void
    {
        $this->user->fitnessProfile()->create([]);
        $id = $this->postJson('/api/weight', ['weight_kg' => 80])->assertSuccessful()->json('id');

        $this->putJson("/api/activity/{$id}", ['metadata' => ['weight_kg' => 5000]])->assertStatus(422);
    }

    public function test_a_retried_workout_submission_is_stored_once(): void
    {
        $payload = [
            'client_request_id' => '7f1f3f0e-1d1a-4a6e-9a57-1a2b3c4d5e6f',
            'exercises' => [['exercise_name' => 'Squat', 'sets' => 3, 'reps' => 5, 'weight_kg' => 60]],
        ];

        $first = $this->postJson('/api/workouts', $payload)->assertSuccessful()->json('id');
        $second = $this->postJson('/api/workouts', $payload)->assertSuccessful()->json('id');

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->user->workoutSessions()->count());
    }

    public function test_impossible_step_counts_are_refused(): void
    {
        foreach ([-500, 'lots', 10_000_000] as $steps) {
            $this->postJson('/api/activity', ['type' => 'steps', 'metadata' => ['steps' => $steps]])->assertStatus(422);
        }
    }
}
