<?php

namespace Tests\Feature\DataIntegrity;

use App\Models\ActivityLog;
use App\Models\Scopes\ExcludeVoided;
use App\Models\User;
use App\Models\WorkoutExercise;
use App\Models\WorkoutPlan;
use App\Models\WorkoutSession;
use App\Services\Ai\AiCoachService;
use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\DTOs\AiResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeAiProvider;
use Tests\TestCase;

class WorkoutVoidingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    /** A plan for today with the named exercises. */
    private function planToday(string ...$names): WorkoutPlan
    {
        $this->postJson('/api/workout-plans', [
            'activity_type' => 'strength',
            'title' => 'Today',
            'exercises' => array_map(fn (string $name) => ['exercise_name' => $name, 'planned_sets' => 3, 'planned_reps' => 5], $names),
        ])->assertSuccessful();

        return $this->user->workoutPlans()->firstOrFail();
    }

    private function tick(WorkoutPlan $plan, string $name, string $status = 'completed'): void
    {
        $exercise = $plan->exercises()->where('exercise_name', $name)->firstOrFail();

        $this->patchJson("/api/workout-plans/{$plan->id}/exercises/{$exercise->id}", ['status' => $status])->assertOk();
    }

    /** @return array<string, string> exercise name => status */
    private function statuses(WorkoutPlan $plan): array
    {
        return $plan->exercises()->pluck('status', 'exercise_name')->all();
    }

    private function historyEntry(): ActivityLog
    {
        return ActivityLog::where('user_id', $this->user->id)->whereNotNull('workout_session_id')->firstOrFail();
    }

    #[Group('voiding-writes')]
    public function test_voiding_a_completed_day_returns_it_to_pending_and_keeps_the_record(): void
    {
        $plan = $this->planToday('Squat', 'Row');
        $this->tick($plan, 'Squat');
        $this->tick($plan, 'Row');
        $this->assertSame('completed', $plan->fresh()->status);

        $this->deleteJson('/api/activity/'.$this->historyEntry()->id)->assertNoContent();

        $plan = $plan->fresh();
        $this->assertSame(['Squat' => 'pending', 'Row' => 'pending'], $this->statuses($plan));
        $this->assertSame('planned', $plan->status);
        $this->assertNull($plan->workout_session_id);
        $this->assertTrue($plan->isReplaceable());
        $this->assertNull($plan->exercises()->first()->performance, 'the voided sets are no longer what was performed');
        $this->assertSame(1, DB::table('workout_sessions')->whereNotNull('voided_at')->count(), 'kept for audit');
        $this->assertSame(2, DB::table('workout_exercises')->count());
    }

    #[Group('voiding-writes')]
    public function test_the_day_can_be_done_again_and_only_the_new_work_counts(): void
    {
        $plan = $this->planToday('Squat');
        $this->tick($plan, 'Squat');
        $this->deleteJson('/api/activity/'.$this->historyEntry()->id)->assertNoContent();

        $this->tick($plan, 'Squat');

        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame(1, WorkoutSession::count());
        $this->assertSame(1, WorkoutExercise::count());
        $this->assertSame(1, ActivityLog::count());
    }

    #[Group('voiding-writes')]
    public function test_a_deliberate_skip_stays_a_skip(): void
    {
        $plan = $this->planToday('Squat', 'Row');
        $this->tick($plan, 'Row', 'skipped');
        $this->tick($plan, 'Squat');

        $this->deleteJson('/api/activity/'.$this->historyEntry()->id)->assertNoContent();

        $this->assertSame(['Squat' => 'pending', 'Row' => 'skipped'], $this->statuses($plan->fresh()));
        $this->assertSame('planned', $plan->fresh()->status);
    }

    #[Group('voiding-writes')]
    public function test_work_recorded_by_another_valid_session_keeps_its_completion(): void
    {
        $plan = $this->planToday('Squat', 'Row');
        $this->tick($plan, 'Squat');
        $this->tick($plan, 'Row');
        $voided = $plan->fresh()->workout_session_id;

        // A second valid session for the same day (older data can look like this): move Row into it.
        $other = WorkoutSession::factory()->for($this->user)->create(['logged_date' => $this->user->localToday()]);
        DB::table('workout_exercises')->where('exercise_name', 'Row')->update(['workout_session_id' => $other->id]);

        $this->deleteJson("/api/workouts/{$voided}")->assertNoContent();

        $plan = $plan->fresh();
        $this->assertSame(['Squat' => 'pending', 'Row' => 'completed'], $this->statuses($plan));
        $this->assertSame($other->id, $plan->workout_session_id);
        $this->assertSame('in_progress', $plan->status);
    }

    #[Group('voiding-writes')]
    public function test_voiding_twice_changes_nothing_the_second_time(): void
    {
        $this->postJson('/api/workouts', ['exercises' => [['exercise_name' => 'Squat', 'sets' => 1, 'reps' => 5, 'weight_kg' => 60]]])->assertSuccessful();
        $entry = $this->historyEntry();

        $this->deleteJson("/api/activity/{$entry->id}")->assertNoContent();
        $voidedAt = DB::table('workout_sessions')->value('voided_at');
        $this->travel(5)->minutes();

        $this->deleteJson("/api/activity/{$entry->id}")->assertNoContent();
        $this->deleteJson("/api/workouts/{$entry->workout_session_id}")->assertNoContent();

        $this->assertSame($voidedAt, DB::table('workout_sessions')->value('voided_at'));
        $this->putJson("/api/activity/{$entry->id}", ['notes' => 'x'])->assertNotFound();
    }

    #[Group('voiding-writes')]
    public function test_another_user_can_neither_see_nor_touch_it(): void
    {
        $this->postJson('/api/workouts', ['exercises' => [['exercise_name' => 'Squat', 'sets' => 1, 'reps' => 5, 'weight_kg' => 60]]])->assertSuccessful();
        $entry = $this->historyEntry();
        ActivityLog::whereKey($entry->id)->delete();   // leave it unlisted, as the old delete did

        Sanctum::actingAs(User::factory()->create());

        $this->assertCount(0, $this->getJson('/api/workouts/unlisted')->assertOk()->json());
        $this->deleteJson("/api/workouts/{$entry->workout_session_id}")->assertForbidden();
        $this->postJson("/api/workouts/{$entry->workout_session_id}/listing")->assertForbidden();
        $this->assertSame(0, DB::table('workout_sessions')->whereNotNull('voided_at')->count());
    }

    #[Group('voiding-writes')]
    public function test_workouts_removed_by_the_old_delete_are_listed_for_review_and_nothing_is_changed(): void
    {
        $this->postJson('/api/workouts', ['exercises' => [['exercise_name' => 'Squat', 'sets' => 1, 'reps' => 5, 'weight_kg' => 60]]])->assertSuccessful();
        $this->postJson('/api/workouts', ['exercises' => [['exercise_name' => 'Row', 'sets' => 1, 'reps' => 5, 'weight_kg' => 40]]])->assertSuccessful();
        ActivityLog::query()->delete();   // what the old delete did: the entry went, the workout stayed

        $listed = $this->getJson('/api/workouts/unlisted')->assertOk()->json();
        $this->assertCount(2, $listed);
        $this->assertSame(2, WorkoutSession::count(), 'listing them changes nothing');

        // The owner keeps one and removes the other.
        $this->postJson("/api/workouts/{$listed[0]['id']}/listing")->assertSuccessful();
        $this->deleteJson("/api/workouts/{$listed[1]['id']}")->assertNoContent();

        $this->assertCount(0, $this->getJson('/api/workouts/unlisted')->json());
        $this->assertSame(1, ActivityLog::count());
        $this->assertSame(1, WorkoutSession::count());
    }

    public function test_a_day_still_being_ticked_off_is_not_reported_as_removed(): void
    {
        $plan = $this->planToday('Squat', 'Row');
        $this->tick($plan, 'Squat');

        $this->assertCount(0, $this->getJson('/api/workouts/unlisted')->assertOk()->json());
    }

    #[Group('voiding-writes')]
    public function test_the_stored_weekly_recap_and_the_dashboard_advice_are_written_again(): void
    {
        config(['ai.api_key' => 'fake']);
        $fake = new FakeAiProvider;
        $fake->queue(new AiResponse(text: 'First advice.'), new AiResponse(text: 'Second advice.'));
        $this->app->instance(AiProvider::class, $fake);
        $this->app->forgetInstance(AiCoachService::class);

        $this->postJson('/api/workouts', ['exercises' => [['exercise_name' => 'Squat', 'sets' => 1, 'reps' => 5, 'weight_kg' => 60]]])->assertSuccessful();
        $this->user->weeklySummaries()->create([
            'week_start' => $this->user->localNow()->startOfWeek()->toDateString(),
            'week_end' => $this->user->localNow()->endOfWeek()->toDateString(),
            'stats' => [], 'coach_insight' => 'You trained once.', 'next_week_focus' => 'More.', 'generated_at' => now(),
        ]);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('coach_recommendation', 'First advice.');

        $this->deleteJson('/api/activity/'.$this->historyEntry()->id)->assertNoContent();

        $this->assertSame(0, $this->user->weeklySummaries()->count());
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('coach_recommendation', 'Second advice.');
    }

    public function test_editing_a_workout_entry_keeps_the_session_in_step(): void
    {
        $this->postJson('/api/workouts', ['exercises' => [['exercise_name' => 'Squat', 'sets' => 1, 'reps' => 5, 'weight_kg' => 60]]])->assertSuccessful();
        $entry = $this->historyEntry();
        $yesterday = $this->user->localNow()->subDay()->toDateString();

        $this->putJson("/api/activity/{$entry->id}", ['logged_date' => $yesterday, 'duration_minutes' => 30])->assertOk();

        $session = WorkoutSession::firstOrFail();
        $this->assertSame($yesterday, $session->logged_date->toDateString());
        $this->assertSame(30, $session->duration_minutes);
        $this->putJson("/api/activity/{$entry->id}", ['metadata' => ['exercise_count' => 9]])->assertStatus(422);
    }

    #[Group('voiding-writes')]
    public function test_the_ownership_and_identity_of_other_records_are_untouched(): void
    {
        $child = User::factory()->create(['name' => 'Synthetic Child']);
        $session = WorkoutSession::factory()->for($child)->create();
        $before = [DB::table('users')->where('id', $child->id)->first(), DB::table('workout_sessions')->where('id', $session->id)->first()];

        $this->postJson('/api/workouts', ['exercises' => [['exercise_name' => 'Squat', 'sets' => 1, 'reps' => 5, 'weight_kg' => 60]]])->assertSuccessful();
        $this->deleteJson('/api/activity/'.$this->historyEntry()->id)->assertNoContent();

        $this->assertEquals($before, [DB::table('users')->where('id', $child->id)->first(), DB::table('workout_sessions')->where('id', $session->id)->first()]);
        $this->assertSame(0, ActivityLog::withoutGlobalScope(ExcludeVoided::class)->where('user_id', $child->id)->count());
    }
}
