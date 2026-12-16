<?php

namespace Tests\Feature\B3;

use App\Models\Conversation;
use App\Models\User;
use App\Models\WorkoutPlan;
use App\Models\WorkoutPlanExercise;
use App\Services\Fitness\ExerciseImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The application's OWN provider bindings (the guarded Gemini classes), with only the network faked. Every other AI test
 * swaps the provider out, so this is what proves an eligible account still reaches it (a guard that refused everyone
 * would pass all of those) and a blocked one produces no HTTP request at all.
 */
class RealProviderPathTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.api_key' => 'fake-key', 'ai.provider' => 'gemini']);
        Http::fake([
            '*generateContent*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'Keep going.']]]]]]),
            '*interactions*' => Http::response(['status' => 'completed', 'outputs' => []]),
            '*' => Http::response([], 500),
        ]);
        config(['filesystems.disks.'.ExerciseImageService::DISK => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/'.ExerciseImageService::DISK)]]);
        Storage::fake(ExerciseImageService::DISK);
    }

    private function toGemini(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'generativelanguage.googleapis.com'))->count();
    }

    /** @return array<string, \Closure(User): void> */
    private function entryPoints(): array
    {
        return [
            'chat' => fn (User $u) => $this->actingAs($u, 'sanctum')->postJson('/api/conversations/'.Conversation::create(['user_id' => $u->id, 'title' => 'c'])->id.'/messages', ['content' => 'hello']),
            'dashboard' => fn (User $u) => $this->actingAs($u, 'sanctum')->getJson('/api/dashboard'),
            'weekly recap' => fn (User $u) => $this->actingAs($u, 'sanctum')->getJson('/api/coach/weekly-summary'),
            'weekly adapt' => fn (User $u) => $this->actingAs($u, 'sanctum')->postJson('/api/weekly-plan/adapt', ['input' => 'easier please']),
            'exercise image' => function (User $u) {
                $plan = WorkoutPlan::factory()->for($u)->create();
                $exercise = WorkoutPlanExercise::factory()->for($plan, 'workoutPlan')->create(['exercise_name' => 'Goblet Squat '.$u->id]);
                $this->actingAs($u, 'sanctum')->postJson("/api/workout-plans/{$plan->id}/exercises/{$exercise->id}/image");
            },
        ];
    }

    public function test_an_eligible_account_reaches_the_provider_from_every_entry_point(): void
    {
        $adult = User::factory()->create();

        foreach ($this->entryPoints() as $name => $call) {
            $before = $this->toGemini();
            $this->app->forgetScopedInstances();
            $call($adult);
            $this->assertGreaterThan($before, $this->toGemini(), "The {$name} path never reached the provider.");
        }
    }

    public function test_a_blocked_account_produces_no_request_from_any_entry_point(): void
    {
        foreach (['unconfirmed' => User::factory()->ageUnconfirmed()->create(), 'child' => User::factory()->supervisedChild()->create()] as $kind => $user) {
            foreach ($this->entryPoints() as $name => $call) {
                $this->app->forgetScopedInstances();
                $call($user);
                $this->assertSame(0, $this->toGemini(), "A {$kind} account reached the provider through {$name}.");
            }
        }

        Http::assertNothingSent();
    }
}
