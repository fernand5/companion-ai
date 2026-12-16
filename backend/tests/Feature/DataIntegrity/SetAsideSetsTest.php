<?php

namespace Tests\Feature\DataIntegrity;

use App\Models\User;
use App\Models\WorkoutPlan;
use App\Models\WorkoutSession;
use App\Models\WorkoutSet;
use App\Services\Ai\Authorization\PlanLoadGuard;
use App\Services\Ai\FitnessContextBuilder;
use App\Services\Fitness\PerformanceContext;
use App\Services\Fitness\Progression\ProgressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Sets a user entered and then unticked are kept for them and count for nothing. */
class SetAsideSetsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private WorkoutPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);

        $this->postJson('/api/workout-plans', [
            'activity_type' => 'strength', 'title' => 'Today',
            'exercises' => [['exercise_name' => 'Bench Press', 'planned_sets' => 3, 'planned_reps' => 5, 'planned_weight_kg' => 50]],
        ])->assertSuccessful();
        $this->plan = $this->user->workoutPlans()->firstOrFail();
    }

    private function url(string $suffix = ''): string
    {
        return "/api/workout-plans/{$this->plan->id}/exercises/{$this->plan->exercises()->firstOrFail()->id}{$suffix}";
    }

    private function enter(float $kg, int $sets = 3): void
    {
        $this->putJson($this->url('/performance'), ['sets' => array_fill(0, $sets, ['reps' => 5, 'weight_kg' => $kg])])->assertOk();
    }

    private function tick(string $status): array
    {
        return $this->patchJson($this->url(), ['status' => $status])->assertOk()->json('exercises.0');
    }

    public function test_unticking_keeps_the_entered_sets_and_ticking_again_brings_them_back(): void
    {
        $this->enter(70);

        $unticked = $this->tick('pending');

        $this->assertSame(70, $unticked['draft']['sets'][0]['weight_kg']);
        $this->assertNull($unticked['performance']);
        $this->assertNull($unticked['actual_weight_kg']);

        $ticked = $this->tick('completed');

        $this->assertNull($ticked['draft']);
        $this->assertSame('entered', $ticked['performance']['recorded_as']);
        $this->assertSame(70, $ticked['performance']['sets'][0]['weight_kg']);
        $this->assertSame(70, $ticked['actual_weight_kg']);
    }

    public function test_skipping_keeps_them_too_and_a_one_tap_done_leaves_nothing_behind(): void
    {
        $this->enter(70);
        $this->assertNotNull($this->tick('skipped')['draft']);
        $this->deleteJson($this->url('/draft'))->assertNoContent();

        $this->tick('completed');   // assumed from the target, nothing typed
        $this->assertNull($this->tick('pending')['draft']);
    }

    public function test_set_aside_sets_count_in_no_calculation(): void
    {
        $this->enter(70);
        $this->tick('pending');

        $this->assertSame(0, WorkoutSession::count());
        $this->assertSame(0, WorkoutSet::count());
        $this->assertCount(0, $this->getJson('/api/workouts?days=30')->json());
        $this->assertSame('', app(PerformanceContext::class)->render($this->user));
        $this->assertSame([], app(ProgressionService::class)->recommendFor($this->user, 'Bench Press')->supportingSessions);
        $this->assertNull(app(PlanLoadGuard::class)->limitFor($this->user, 'bench-press'));
        $builder = app(FitnessContextBuilder::class);
        $prompt = $builder->toPromptText($builder->build($this->user, 'today?'));
        $this->assertStringNotContainsString('draft', $prompt);
        $this->assertStringNotContainsString('"weight_kg":70', $prompt);
    }

    public function test_a_day_holding_them_is_not_replaced_until_they_are_logged_or_discarded(): void
    {
        $this->enter(70);
        $this->tick('pending');
        $replacement = ['activity_type' => 'strength', 'title' => 'Other', 'exercises' => [['exercise_name' => 'Lunge']]];

        $this->assertFalse($this->plan->fresh()->isReplaceable());
        $this->postJson('/api/workout-plans', $replacement)->assertStatus(422)->assertJsonValidationErrorFor('planned_date');
        $this->assertSame('Bench Press', $this->plan->exercises()->first()->exercise_name);

        $this->deleteJson($this->url('/draft'))->assertNoContent();
        $this->deleteJson($this->url('/draft'))->assertNoContent();   // repeatable

        $this->postJson('/api/workout-plans', $replacement)->assertSuccessful();
    }

    public function test_entering_new_numbers_replaces_what_was_set_aside(): void
    {
        $this->enter(70);
        $this->tick('pending');

        $this->enter(60);

        $this->assertNull(DB::table('workout_plan_exercises')->value('draft_performance'));
        $this->assertSame(60.0, (float) WorkoutSet::max('weight_kg'));
    }

    public function test_only_the_owner_can_discard(): void
    {
        $this->enter(70);
        $this->tick('pending');
        $url = $this->url('/draft');

        Sanctum::actingAs(User::factory()->create());

        $this->deleteJson($url)->assertForbidden();
        $this->assertNotNull(DB::table('workout_plan_exercises')->value('draft_performance'));
    }
}
