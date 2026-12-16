<?php

namespace Tests\Feature\B3;

use App\Models\FitnessProfile;
use App\Models\User;
use App\Models\WorkoutPlan;
use App\Services\Fitness\WorkoutPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A restricted or under-18 account is never offered, and cannot apply, a heavier load (F30, fitness safety). */
class RestrictedProgressionTest extends TestCase
{
    use RefreshDatabase;

    /** Three completed sessions at the top of the range, and an upcoming one: the case that earns a suggestion. */
    private function readyToProgress(User $user): void
    {
        $plans = app(WorkoutPlanService::class);
        $make = fn (int $offset) => $plans->createOrReplace($user, [
            'planned_date' => now()->addDays($offset)->toDateString(), 'activity_type' => 'strength', 'title' => "Bench {$offset}",
            'exercises' => [['exercise_name' => 'Bench Press', 'planned_sets' => 3, 'planned_reps' => 8, 'planned_weight_kg' => 40]],
        ]);

        foreach ([-9, -6, -3] as $offset) {
            $plan = $make($offset);
            $this->actingAs($user, 'sanctum')->putJson("/api/workout-plans/{$plan->id}/exercises/{$plan->exercises()->first()->id}/performance", [
                'sets' => array_fill(0, 3, ['reps' => 8, 'weight_kg' => 40]),
            ])->assertOk();
        }

        $make(2);
    }

    private function proposalFor(User $user): ?string
    {
        $items = $this->actingAs($user, 'sanctum')->getJson('/api/progression/recommendations')->assertOk()->json('data');

        return collect($items)->pluck('proposal.id')->filter()->first();
    }

    public function test_an_adult_still_gets_a_suggestion_from_the_same_history(): void
    {
        $adult = User::factory()->create();
        $this->readyToProgress($adult);

        $this->assertNotNull($this->proposalFor($adult), 'The fixture must earn a suggestion, or the refusals below prove nothing.');
    }

    public function test_a_restricted_account_is_offered_nothing(): void
    {
        $child = User::factory()->supervisedChild()->create();
        $this->readyToProgress($child);

        $this->actingAs($child, 'sanctum')->getJson('/api/progression/recommendations')->assertOk()
            ->assertJsonPath('data', [])->assertJsonPath('summary.suggested', 0);
    }

    public function test_a_profile_age_under_18_is_offered_nothing(): void
    {
        $user = User::factory()->create();
        FitnessProfile::create(['user_id' => $user->id, 'age' => 12]);
        $this->readyToProgress($user);

        $this->actingAs($user, 'sanctum')->getJson('/api/progression/recommendations')->assertOk()->assertJsonPath('data', []);
    }

    public function test_a_proposal_issued_before_the_restriction_cannot_be_applied_after_it(): void
    {
        $user = User::factory()->create();
        $this->readyToProgress($user);
        $proposal = $this->proposalFor($user);
        $weights = fn () => WorkoutPlan::where('user_id', $user->id)->with('exercises')->get()->pluck('exercises')->flatten()->pluck('planned_weight_kg', 'id')->all();
        $before = $weights();

        $this->artisan('accounts:age-status', ['user' => $user->id, 'status' => 'supervised_child'])->assertSuccessful();

        $this->actingAs($user->fresh(), 'sanctum')->postJson('/api/progression/approvals', ['proposal' => $proposal])
            ->assertForbidden()->assertJsonPath('code', 'progression_not_available');
        $this->assertEquals($before, $weights());
    }
}
