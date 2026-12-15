<?php

namespace Tests\Feature\DataIntegrity;

use App\Models\ActivityLog;
use App\Models\User;
use App\Models\WorkoutSession;
use App\Services\Fitness\RequestReplay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class DuplicateAndValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
    }

    private function workout(?string $requestId): array
    {
        return array_filter([
            'client_request_id' => $requestId,
            'exercises' => [['exercise_name' => 'Squat', 'sets' => 1, 'reps' => 5, 'weight_kg' => 60]],
        ]);
    }

    public function test_a_weight_and_a_quick_entry_are_also_stored_once_per_request(): void
    {
        $this->user->fitnessProfile()->create([]);

        foreach ([['/api/weight', ['weight_kg' => 80]], ['/api/activity', ['type' => 'steps', 'metadata' => ['steps' => 100]]]] as [$url, $body]) {
            $body['client_request_id'] = (string) Str::uuid();
            $first = $this->postJson($url, $body)->assertSuccessful()->json('id');
            $this->assertSame($first, $this->postJson($url, $body)->assertSuccessful()->json('id'));
        }

        $this->assertSame(2, ActivityLog::count());
    }

    public function test_the_same_workout_done_twice_on_purpose_is_two_workouts(): void
    {
        $this->postJson('/api/workouts', $this->workout((string) Str::uuid()))->assertSuccessful();
        $this->postJson('/api/workouts', $this->workout((string) Str::uuid()))->assertSuccessful();
        $this->postJson('/api/workouts', $this->workout(null))->assertSuccessful();
        $this->postJson('/api/workouts', $this->workout(null))->assertSuccessful();

        $this->assertSame(4, WorkoutSession::count());
    }

    public function test_a_request_id_belongs_to_one_user(): void
    {
        $id = (string) Str::uuid();
        $mine = $this->postJson('/api/workouts', $this->workout($id))->assertSuccessful()->json('id');

        Sanctum::actingAs(User::factory()->create());
        $theirs = $this->postJson('/api/workouts', $this->workout($id))->assertSuccessful()->json('id');

        $this->assertNotSame($mine, $theirs);
    }

    public function test_two_requests_that_arrive_together_end_as_one_record(): void
    {
        $id = (string) Str::uuid();
        $make = fn () => $this->user->workoutSessions()->create(['logged_date' => $this->user->localToday(), 'client_request_id' => $id]);
        $winner = null;

        // The other request commits after this one looked and found nothing.
        $result = RequestReplay::once($this->user, WorkoutSession::class, $id, function () use ($make, &$winner) {
            $winner = $make();

            return $make();
        });

        $this->assertSame($winner->id, $result->id);
        $this->assertSame(1, WorkoutSession::count());
    }

    #[Group('voiding-writes')]
    public function test_a_late_retry_does_not_bring_back_a_removed_workout(): void
    {
        $body = $this->workout((string) Str::uuid());
        $this->postJson('/api/workouts', $body)->assertSuccessful();
        $this->deleteJson('/api/activity/'.ActivityLog::firstOrFail()->id)->assertNoContent();

        $this->postJson('/api/workouts', $body)->assertStatus(422);
        $this->assertSame(0, WorkoutSession::count());
    }

    #[Group('voiding-writes')]
    public function test_the_new_refusals_are_worded_in_the_users_language(): void
    {
        $this->user->update(['locale' => 'es']);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->user->fresh());

        $this->postJson('/api/activity', ['type' => 'steps', 'metadata' => ['steps' => -1]])
            ->assertStatus(422)->assertJsonPath('message', 'Los pasos deben ser un número entero de 0 a 200.000.');

        $body = $this->workout((string) Str::uuid());
        $this->postJson('/api/workouts', $body)->assertSuccessful();
        $this->deleteJson('/api/activity/'.ActivityLog::firstOrFail()->id)->assertNoContent();
        $this->postJson('/api/workouts', $body)
            ->assertStatus(422)->assertJsonPath('message', 'Ese registro ya se había guardado y después se eliminó.');
    }

    public function test_step_counts_are_bounded_and_other_details_are_kept(): void
    {
        foreach ([-1, 'lots', 3.5, true, 200_001] as $steps) {
            $this->postJson('/api/activity', ['type' => 'steps', 'metadata' => ['steps' => $steps]])->assertStatus(422);
        }
        foreach ([0, '6000', 200_000] as $steps) {
            $this->postJson('/api/activity', ['type' => 'steps', 'metadata' => ['steps' => $steps]])->assertSuccessful();
        }

        $this->postJson('/api/activity', ['type' => 'sport', 'metadata' => ['sport' => 'Football']])
            ->assertSuccessful()->assertJsonPath('metadata.sport', 'Football');
        $this->postJson('/api/activity', ['type' => 'treadmill', 'metadata' => ['intervals' => [['minutes' => 5, 'speed_kmh' => 9]]]])
            ->assertSuccessful()->assertJsonPath('metadata.intervals.0.minutes', 5);
    }
}
