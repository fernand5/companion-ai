<?php

namespace Tests\Feature\DataIntegrity;

use App\Models\User;
use App\Models\WorkoutSet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class BodyWeightCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->user->fitnessProfile()->create([]);
        Sanctum::actingAs($this->user);
    }

    private function weigh(float $kg, int $daysAgo = 0): int
    {
        return $this->postJson('/api/weight', ['weight_kg' => $kg, 'logged_date' => $this->user->localNow()->subDays($daysAgo)->toDateString()])
            ->assertSuccessful()->json('id');
    }

    private function profileWeight(): ?float
    {
        $weight = $this->user->fitnessProfile()->first()->weight_kg;

        return $weight === null ? null : (float) $weight;
    }

    private function correct(int $id, float|string $kg): void
    {
        $this->putJson("/api/activity/{$id}", ['metadata' => ['weight_kg' => $kg]])->assertOk();
    }

    public function test_correcting_an_older_measurement_leaves_the_current_weight(): void
    {
        $older = $this->weigh(80, 5);
        $this->weigh(82);

        $this->correct($older, 70);

        $this->assertSame(82.0, $this->profileWeight());
    }

    #[Group('voiding-writes')]
    public function test_removing_an_older_measurement_leaves_the_current_weight(): void
    {
        $older = $this->weigh(80, 5);
        $this->weigh(82);

        $this->deleteJson("/api/activity/{$older}")->assertNoContent();

        $this->assertSame(82.0, $this->profileWeight());
    }

    #[Group('voiding-writes')]
    public function test_removing_the_only_measurement_clears_the_weight_and_invents_nothing(): void
    {
        $only = $this->weigh(95);

        $this->deleteJson("/api/activity/{$only}")->assertNoContent();

        $this->assertNull($this->profileWeight());
        $this->assertCount(0, $this->getJson('/api/weight')->assertOk()->json());
    }

    #[Group('voiding-writes')]
    public function test_two_measurements_on_one_date_the_later_one_counts_and_then_the_earlier(): void
    {
        $this->weigh(80);
        $this->travel(1)->seconds();
        $second = $this->weigh(81);
        $this->assertSame(81.0, $this->profileWeight());

        $this->deleteJson("/api/activity/{$second}")->assertNoContent();

        $this->assertSame(80.0, $this->profileWeight());
    }

    #[Group('voiding-writes')]
    public function test_a_backdated_measurement_does_not_replace_a_newer_one_until_it_becomes_the_newest(): void
    {
        $current = $this->weigh(82, 1);
        $backdated = $this->weigh(75, 10);
        $this->assertSame(82.0, $this->profileWeight());

        // Moving its date forward makes it the newest.
        $this->putJson("/api/activity/{$backdated}", ['logged_date' => $this->user->localToday()])->assertOk();
        $this->assertSame(75.0, $this->profileWeight());

        $this->deleteJson("/api/activity/{$backdated}")->assertNoContent();
        $this->assertSame(82.0, $this->profileWeight());
        $this->assertNotSame(0, $current);
    }

    #[Group('voiding-writes')]
    public function test_a_weight_the_user_set_on_the_profile_is_left_alone(): void
    {
        $id = $this->weigh(180);
        $this->putJson('/api/profile', ['weight_kg' => 79])->assertSuccessful();

        $this->deleteJson("/api/activity/{$id}")->assertNoContent();

        $this->assertSame(79.0, $this->profileWeight());
    }

    public function test_invalid_corrections_are_refused_and_change_nothing(): void
    {
        $id = $this->weigh(80);

        foreach ([['weight_kg' => 5], ['weight_kg' => 5000], ['weight_kg' => 'heavy'], ['lbs' => 176]] as $metadata) {
            $this->putJson("/api/activity/{$id}", ['metadata' => $metadata])->assertStatus(422);
        }
        $this->putJson("/api/activity/{$id}", ['logged_date' => $this->user->localNow()->addDay()->toDateString()])->assertStatus(422);

        $this->assertSame(80.0, $this->profileWeight());
        $this->assertSame(80.0, (float) $this->getJson('/api/weight')->json('0.metadata.weight_kg'));
    }

    #[Group('voiding-writes')]
    public function test_another_user_cannot_correct_or_remove_it(): void
    {
        $id = $this->weigh(80);
        Sanctum::actingAs(User::factory()->create());

        $this->putJson("/api/activity/{$id}", ['metadata' => ['weight_kg' => 40]])->assertForbidden();
        $this->deleteJson("/api/activity/{$id}")->assertForbidden();
        $this->assertSame(80.0, $this->profileWeight());
    }

    #[Group('voiding-writes')]
    public function test_correcting_body_weight_never_changes_a_recorded_load(): void
    {
        $this->postJson('/api/workouts', ['exercises' => [['exercise_name' => 'Squat', 'sets' => 1, 'reps' => 5, 'weight_kg' => 60]]])->assertSuccessful();
        $id = $this->weigh(80);

        $this->correct($id, 90);
        $this->deleteJson("/api/activity/{$id}")->assertNoContent();

        $this->assertSame(60.0, (float) WorkoutSet::firstOrFail()->weight_kg);
    }
}
