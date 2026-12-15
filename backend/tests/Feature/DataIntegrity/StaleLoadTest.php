<?php

namespace Tests\Feature\DataIntegrity;

use App\Models\ActivityLog;
use App\Models\Message;
use App\Models\User;
use App\Models\WorkoutPlan;
use App\Models\WorkoutPlanExercise;
use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\DTOs\AiResponse;
use App\Services\Ai\DTOs\ToolCallRequest;
use App\Services\Ai\FitnessContextBuilder;
use App\Services\Fitness\WorkoutPlanService;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeAiProvider;
use Tests\Support\PerformanceEval\PerformanceEvalCase;

/** A weight that rested on a record which was then removed: flagged where it is, and never written again. */
#[Group('voiding-writes')]
class StaleLoadTest extends PerformanceEvalCase
{
    private FakeAiProvider $fake;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->user = $this->newUser();
        $this->fake = new FakeAiProvider;
        $this->app->instance(AiProvider::class, $this->fake);
    }

    private function logBench(float $kg): void
    {
        $this->actingAs($this->user, 'sanctum')->postJson('/api/workouts', [
            'logged_date' => $this->user->localNow()->subDays(2)->toDateString(),
            'exercises' => [['exercise_name' => 'Bench Press', 'sets' => 3, 'reps' => 5, 'weight_kg' => $kg]],
        ])->assertSuccessful();
    }

    private function removeHeaviest(): int
    {
        $log = ActivityLog::where('user_id', $this->user->id)->whereNotNull('workout_session_id')->latest('id')->firstOrFail();
        $this->actingAs($this->user, 'sanctum')->deleteJson("/api/activity/{$log->id}")->assertNoContent();

        return $log->workout_session_id;
    }

    private function planWithBench(float $kg, int $daysAhead = 0): WorkoutPlan
    {
        return app(WorkoutPlanService::class)->createOrReplace($this->user, [
            'planned_date' => $this->user->localNow()->addDays($daysAhead)->toDateString(), 'activity_type' => 'strength', 'title' => 'Next',
            'exercises' => [['exercise_name' => 'Bench Press', 'planned_sets' => 3, 'planned_reps' => 5, 'planned_weight_kg' => $kg]],
        ], replaceExisting: true);
    }

    private function shownWarning(): ?string
    {
        return $this->actingAs($this->user, 'sanctum')->getJson('/api/workout-plans')->assertOk()->json('exercises.0.load_warning');
    }

    private function coachContext(): string
    {
        $builder = app(FitnessContextBuilder::class);

        return $builder->toPromptText($builder->build($this->user, 'what today?'));
    }

    public function test_a_planned_weight_that_rested_on_a_removed_record_is_flagged_and_not_changed(): void
    {
        $this->logBench(60);
        $this->logBench(200);
        $this->planWithBench(200);
        $this->assertNull($this->shownWarning());

        $session = $this->removeHeaviest();

        $this->assertSame('evidence_removed', $this->shownWarning());
        $this->assertStringContainsString('Do not treat it as a baseline', $this->coachContext());
        $this->assertSame(200.0, (float) WorkoutPlanExercise::firstOrFail()->planned_weight_kg, 'flagged, not changed');

        $this->actingAs($this->user, 'sanctum')->postJson("/api/workouts/{$session}/restore")->assertNoContent();

        $this->assertNull($this->shownWarning());
        $this->assertStringNotContainsString('Do not treat it as a baseline', $this->coachContext());
    }

    public function test_a_weight_the_remaining_records_still_support_is_not_flagged(): void
    {
        $this->logBench(60);
        $this->logBench(200);
        $this->planWithBench(65);   // within one step of the 60 kg that still stands

        $this->removeHeaviest();

        $this->assertNull($this->shownWarning());
    }

    public function test_a_finished_exercise_is_history_and_is_not_flagged(): void
    {
        $this->logBench(200);
        $plan = $this->planWithBench(200);
        $exercise = $plan->exercises->first();
        $this->actingAs($this->user, 'sanctum')->patchJson("/api/workout-plans/{$plan->id}/exercises/{$exercise->id}", ['status' => 'skipped'])->assertOk();

        $this->removeHeaviest();

        $this->assertNull($this->shownWarning());
    }

    public function test_the_coach_cannot_write_the_removed_weight_again_even_if_the_chat_still_says_it(): void
    {
        $this->logBench(200);
        $this->planWithBench(200, 3);
        $this->removeHeaviest();

        $conversation = $this->actingAs($this->user, 'sanctum')->postJson('/api/conversations', [])->json('id');
        Message::create(['conversation_id' => $conversation, 'role' => 'assistant', 'content' => 'Last time you benched 200 kg.']);
        Cache::flush();
        $this->fake->queue(new AiResponse(text: null, toolCalls: [new ToolCallRequest(id: 'c', name: 'create_workout_plan', arguments: [
            'activity_type' => 'strength', 'title' => 'Today', 'decision_summary' => 'As before.', 'reasoning_factors' => ['History'],
            'exercises' => [['exercise_name' => 'Bench Press', 'planned_sets' => 3, 'planned_reps' => 5, 'planned_weight_kg' => 200]],
        ])]), new AiResponse(text: 'Here is today.'));

        $this->ask($this->user, 'what should I do today?', $conversation);

        $today = WorkoutPlan::whereDate('planned_date', $this->user->localToday())->first();
        $this->assertNotNull($today);
        $this->assertNull($today->exercises->first()->planned_weight_kg);
    }

    public function test_a_replacement_confirmed_after_the_record_was_removed_does_not_carry_its_weight(): void
    {
        $this->logBench(200);
        $this->planWithBench(40);
        Cache::flush();
        $this->fake->queue(new AiResponse(text: "Try this:\n1. Bench Press 3x5 at 200 kg"));
        $conversation = $this->ask($this->user, 'Give me a bench session')['conversation'];
        $this->fake->queue(new AiResponse(text: null, toolCalls: [new ToolCallRequest(id: 'c', name: 'create_workout_plan', arguments: [
            'activity_type' => 'strength', 'title' => 'Heavy bench', 'decision_summary' => 'Saved as asked.', 'reasoning_factors' => ['You asked'],
            'exercises' => [['exercise_name' => 'Bench Press', 'planned_sets' => 3, 'planned_reps' => 5, 'planned_weight_kg' => 200]],
        ])]), new AiResponse(text: 'Asked.'));
        $this->ask($this->user, 'Add this workout to my dashboard', $conversation);

        $this->assertSame('Next', WorkoutPlan::whereDate('planned_date', $this->user->localToday())->value('title'), 'asked, not yet replaced');
        $this->removeHeaviest();
        Cache::flush();
        $this->ask($this->user, 'yes', $conversation);

        $plan = WorkoutPlan::whereDate('planned_date', $this->user->localToday())->firstOrFail();
        $this->assertSame('Heavy bench', $plan->title, 'the confirmation was honoured');
        $this->assertNull($plan->exercises->first()->planned_weight_kg, 'without the weight whose record is gone');
    }
}
