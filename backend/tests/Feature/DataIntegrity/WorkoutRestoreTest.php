<?php

namespace Tests\Feature\DataIntegrity;

use App\Models\ActivityLog;
use App\Models\User;
use App\Models\WorkoutPlan;
use App\Models\WorkoutSession;
use App\Services\Fitness\AdherenceService;
use App\Services\Fitness\PerformanceContext;
use App\Services\Fitness\Progression\ProgressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('voiding-writes')]
class WorkoutRestoreTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    private function logBench(): int
    {
        return $this->postJson('/api/workouts', ['exercises' => [['exercise_name' => 'Bench Press', 'sets' => 3, 'reps' => 5, 'weight_kg' => 80]]])
            ->assertSuccessful()->json('id');
    }

    private function remove(int $session): void
    {
        $this->deleteJson("/api/workouts/{$session}")->assertNoContent();
    }

    private function planToday(string ...$names): WorkoutPlan
    {
        $this->postJson('/api/workout-plans', [
            'activity_type' => 'strength', 'title' => 'Today',
            'exercises' => array_map(fn (string $name) => ['exercise_name' => $name, 'planned_sets' => 3, 'planned_reps' => 5], $names),
        ])->assertSuccessful();

        return $this->user->workoutPlans()->firstOrFail();
    }

    private function setStatus(WorkoutPlan $plan, string $name, string $status): void
    {
        $exercise = $plan->exercises()->where('exercise_name', $name)->firstOrFail();
        $this->patchJson("/api/workout-plans/{$plan->id}/exercises/{$exercise->id}", ['status' => $status])->assertOk();
    }

    private function enterSets(WorkoutPlan $plan, string $name, int $count, float $kg): void
    {
        $exercise = $plan->exercises()->where('exercise_name', $name)->firstOrFail();
        $this->putJson("/api/workout-plans/{$plan->id}/exercises/{$exercise->id}/performance", [
            'sets' => array_fill(0, $count, ['reps' => 5, 'weight_kg' => $kg]),
        ])->assertOk();
    }

    /** Everything the plan day says, for an exact before-and-after comparison. */
    private function day(WorkoutPlan $plan): array
    {
        return [
            $plan->fresh()->status,
            $plan->fresh()->workout_session_id,
            $plan->exercises()->get(['exercise_name', 'status', 'actual_sets', 'actual_reps', 'actual_weight_kg'])->toArray(),
        ];
    }

    public function test_removed_workouts_can_be_reviewed_and_count_for_nothing_until_restored(): void
    {
        $session = $this->logBench();
        $this->remove($session);

        $removed = $this->getJson('/api/workouts/removed')->assertOk()->json();
        $this->assertSame([$session], array_column($removed, 'id'));
        $this->assertSame(80, $removed[0]['exercises'][0]['performed_sets'][0]['weight_kg']);
        $this->assertNotNull($removed[0]['voided_at']);
        $this->assertCount(0, $this->getJson('/api/workouts?days=30')->json());
        $this->assertSame('', app(PerformanceContext::class)->render($this->user));

        $this->postJson("/api/workouts/{$session}/restore")->assertNoContent();

        $this->assertCount(0, $this->getJson('/api/workouts/removed')->json());
        $this->assertCount(1, $this->getJson('/api/workouts?days=30')->json());
        $this->assertCount(1, $this->getJson('/api/activity')->json());
        $this->assertCount(1, $this->getJson('/api/exercises/bench-press/history')->json('sessions'));
        $this->assertStringContainsString('Bench Press', app(PerformanceContext::class)->render($this->user));
        $this->assertNotEmpty(app(ProgressionService::class)->recommendFor($this->user, 'Bench Press')->supportingSessions);
    }

    public function test_restoring_puts_the_plan_day_back_exactly_and_repeating_changes_nothing(): void
    {
        $plan = $this->planToday('Squat', 'Row', 'Plank');
        $this->enterSets($plan, 'Squat', 2, 100);   // fewer sets than planned: partial
        $this->setStatus($plan, 'Row', 'completed');   // assumed from the target
        $this->setStatus($plan, 'Plank', 'skipped');
        $before = $this->day($plan);
        $adherence = app(AdherenceService::class)->summary($this->user, $this->user->localToday(), $this->user->localToday());
        $session = $plan->fresh()->workout_session_id;

        $this->remove($session);
        $this->postJson("/api/workouts/{$session}/restore")->assertNoContent();

        $this->assertEquals($before, $this->day($plan));
        $this->assertEquals($adherence, app(AdherenceService::class)->summary($this->user, $this->user->localToday(), $this->user->localToday()));

        $updated = DB::table('workout_sessions')->value('updated_at');
        $this->travel(2)->minutes();
        $this->postJson("/api/workouts/{$session}/restore")->assertNoContent();
        $this->assertSame($updated, DB::table('workout_sessions')->value('updated_at'));
        $this->assertSame(1, ActivityLog::count());
    }

    public function test_a_day_recorded_again_is_not_overwritten(): void
    {
        $plan = $this->planToday('Squat');
        $this->enterSets($plan, 'Squat', 3, 100);
        $old = $plan->fresh()->workout_session_id;
        $this->remove($old);
        $this->enterSets($plan, 'Squat', 3, 60);
        $after = $this->day($plan);

        $this->postJson("/api/workouts/{$old}/restore")->assertStatus(422)->assertJsonValidationErrorFor('workout');

        $this->assertEquals($after, $this->day($plan));
        $this->assertSame(1, WorkoutSession::count());
        $this->assertNotNull(DB::table('workout_sessions')->where('id', $old)->value('voided_at'));
    }

    public function test_a_later_skip_is_not_overwritten_and_the_reason_is_in_the_users_language(): void
    {
        $plan = $this->planToday('Squat');
        $this->enterSets($plan, 'Squat', 3, 100);
        $session = $plan->fresh()->workout_session_id;
        $this->remove($session);
        $this->setStatus($plan, 'Squat', 'skipped');

        $this->user->update(['locale' => 'es']);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->user->fresh());

        $message = $this->postJson("/api/workouts/{$session}/restore")->assertStatus(422)->json('message');

        $this->assertStringContainsString('se omitió después', $message);
        $this->assertSame('skipped', $plan->exercises()->first()->status);
    }

    public function test_nobody_else_can_list_or_restore_it(): void
    {
        $session = $this->logBench();
        $this->remove($session);

        Sanctum::actingAs(User::factory()->create(['name' => 'Synthetic Child']));

        $this->assertCount(0, $this->getJson('/api/workouts/removed')->assertOk()->json());
        $this->postJson("/api/workouts/{$session}/restore")->assertForbidden();
        $this->assertNotNull(DB::table('workout_sessions')->value('voided_at'));
    }

    public function test_a_plan_that_was_replaced_meanwhile_is_left_alone(): void
    {
        $plan = $this->planToday('Squat');
        $this->enterSets($plan, 'Squat', 3, 100);
        $session = $plan->fresh()->workout_session_id;
        $this->remove($session);
        $this->planToday('Lunge');   // the user replaces the day; the old exercises are gone

        $this->postJson("/api/workouts/{$session}/restore")->assertNoContent();

        $this->assertSame(['Lunge' => 'pending'], $plan->exercises()->pluck('status', 'exercise_name')->all());
        $this->assertNull($plan->fresh()->workout_session_id);
        $this->assertSame(1, ActivityLog::count(), 'restored as a workout of its own');
    }
}
