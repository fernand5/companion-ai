<?php

namespace Tests\Feature\DataIntegrity;

use App\Models\ActivityLog;
use App\Models\User;
use App\Models\WorkoutPlanExercise;
use App\Services\Fitness\WorkoutPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/** A suggestion, or a "keep as it is", that rested on a workout that was then voided. */
class VoidedEvidenceProgressionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);

        app(WorkoutPlanService::class)->createOrReplace($this->user, [
            'planned_date' => $this->user->localNow()->addDays(2)->toDateString(), 'activity_type' => 'strength', 'title' => 'Next',
            'exercises' => [['exercise_name' => 'Bench Press', 'planned_sets' => 3, 'planned_reps' => 10, 'planned_weight_kg' => 40]],
        ]);
    }

    /** A planned day done as planned, with the numbers entered: only that gives progression a target to judge. */
    private function logBenchDaysAgo(int $daysAgo): void
    {
        $plan = app(WorkoutPlanService::class)->createOrReplace($this->user, [
            'planned_date' => $this->user->localNow()->subDays($daysAgo)->toDateString(), 'activity_type' => 'strength', 'title' => 'Done',
            'exercises' => [['exercise_name' => 'Bench Press', 'planned_sets' => 3, 'planned_reps' => 10, 'planned_weight_kg' => 40]],
        ]);

        $this->putJson("/api/workout-plans/{$plan->id}/exercises/{$plan->exercises->first()->id}/performance", [
            'sets' => array_fill(0, 3, ['reps' => 10, 'weight_kg' => 40]),
        ])->assertOk();
    }

    private function item(): array
    {
        return $this->getJson('/api/progression/recommendations')->assertOk()->json('data.0');
    }

    private function voidNewest(): void
    {
        $this->deleteJson('/api/activity/'.ActivityLog::latest('id')->firstOrFail()->id)->assertNoContent();
    }

    /** The load on the upcoming day, which is the first plan made here. */
    private function plannedWeight(): float
    {
        return (float) WorkoutPlanExercise::orderBy('id')->firstOrFail()->planned_weight_kg;
    }

    #[Group('voiding-writes')]
    public function test_approving_a_suggestion_whose_evidence_was_voided_is_refused_and_changes_nothing(): void
    {
        foreach ([9, 5, 2] as $daysAgo) {
            $this->logBenchDaysAgo($daysAgo);
        }
        $proposal = $this->item()['proposal']['id'];

        $this->voidNewest();

        $this->assertFalse($this->postJson('/api/progression/approvals', ['proposal' => $proposal])->isSuccessful());
        $this->assertSame(40.0, $this->plannedWeight());
    }

    #[Group('voiding-writes')]
    public function test_a_kept_suggestion_does_not_stay_hidden_once_the_evidence_changes(): void
    {
        foreach ([12, 9, 5, 2] as $daysAgo) {
            $this->logBenchDaysAgo($daysAgo);
        }
        $this->postJson('/api/progression/rejections', ['proposal' => $this->item()['proposal']['id']])->assertSuccessful();
        $this->assertNotNull($this->item()['dismissed']);

        $this->voidNewest();

        $this->assertNull($this->item()['dismissed']);
    }
}
