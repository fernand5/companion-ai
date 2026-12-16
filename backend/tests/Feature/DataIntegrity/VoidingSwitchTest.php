<?php

namespace Tests\Feature\DataIntegrity;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** With voiding switched off nothing can be voided or restored, and what already is stays out of every figure. */
class VoidingSwitchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $session;

    protected function setUp(): void
    {
        parent::setUp();

        config(['fitness.voiding_enabled' => false]);
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $this->session = $this->postJson('/api/workouts', ['exercises' => [['exercise_name' => 'Squat', 'sets' => 1, 'reps' => 5, 'weight_kg' => 60]]])
            ->assertSuccessful()->json('id');
    }

    public function test_nothing_can_be_voided_or_restored_and_nothing_changes(): void
    {
        $entry = $this->getJson('/api/activity')->json('0.id');

        $this->deleteJson("/api/activity/{$entry}")->assertStatus(422)->assertJsonValidationErrorFor('record');
        $this->deleteJson("/api/workouts/{$this->session}")->assertStatus(422);
        $this->postJson("/api/workouts/{$this->session}/restore")->assertStatus(422);

        $this->assertSame(1, DB::table('activity_logs')->whereNull('voided_at')->count());
        $this->assertSame(1, DB::table('workout_sessions')->whereNull('voided_at')->count());
    }

    public function test_records_voided_earlier_still_count_for_nothing(): void
    {
        // As after switching the feature off again (the rollback).
        DB::table('workout_sessions')->update(['voided_at' => now()]);
        DB::table('activity_logs')->update(['voided_at' => now()]);

        $this->assertCount(0, $this->getJson('/api/workouts?days=30')->json());
        $this->assertCount(0, $this->getJson('/api/activity')->json());
        $this->assertCount(0, $this->getJson('/api/exercises/squat/history')->json('sessions'));
        $this->assertCount(1, $this->getJson('/api/workouts/removed')->json(), 'they can still be reviewed');
    }

    public function test_the_refusal_is_in_the_users_language(): void
    {
        $this->user->update(['locale' => 'es']);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->user->fresh());

        $this->deleteJson("/api/workouts/{$this->session}")->assertStatus(422)->assertJsonPath('message', 'Por ahora no se pueden quitar ni restaurar registros.');
    }
}
