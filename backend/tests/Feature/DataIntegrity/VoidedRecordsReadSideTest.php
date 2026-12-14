<?php

namespace Tests\Feature\DataIntegrity;

use App\Models\ActivityLog;
use App\Models\User;
use App\Models\WorkoutExercise;
use App\Models\WorkoutSession;
use App\Services\Ai\Authorization\PlanLoadGuard;
use App\Services\Ai\FitnessContextBuilder;
use App\Services\Fitness\AdherenceService;
use App\Services\Fitness\PerformanceContext;
use App\Services\Fitness\Progression\ProgressionService;
use App\Services\Tools\GetRecentWorkoutsTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Every reader ignores a record once it is marked voided. The mark is set directly here, so this holds
 * on its own, before anything in the application can void (the rollback-safe half of the change).
 */
class VoidedRecordsReadSideTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);

        $this->postJson('/api/workouts', ['exercises' => [['exercise_name' => 'Bench Press', 'sets' => 3, 'reps' => 5, 'weight_kg' => 200]]])->assertSuccessful();

        DB::table('workout_sessions')->update(['voided_at' => now()]);
        DB::table('activity_logs')->update(['voided_at' => now()]);
    }

    public function test_no_model_read_returns_a_voided_record(): void
    {
        $this->assertSame(0, WorkoutSession::count());
        $this->assertSame(0, WorkoutExercise::count());
        $this->assertSame(0, ActivityLog::count());
        $this->assertSame(1, DB::table('workout_sessions')->count(), 'the record itself is kept');
    }

    public function test_the_api_does_not_return_it(): void
    {
        $this->assertCount(0, $this->getJson('/api/workouts?days=30')->assertOk()->json());
        $this->assertCount(0, $this->getJson('/api/activity')->assertOk()->json());
        $this->assertCount(0, $this->getJson('/api/exercises/bench-press/history')->assertOk()->json('sessions'));
        $this->assertSame(0, $this->getJson('/api/progress')->assertOk()->json('summary.workouts_this_week'));

        $today = collect($this->getJson('/api/weekly-plan/overview')->assertOk()->json('days'))->firstWhere('is_today', true);
        $this->assertSame([], $today['activities']);
    }

    public function test_adherence_does_not_count_the_day(): void
    {
        $day = $this->user->localToday();

        $this->assertSame(0, app(AdherenceService::class)->summary($this->user, $day, $day)['active_days']);
    }

    public function test_the_coach_is_told_nothing_about_it(): void
    {
        $this->assertSame('', app(PerformanceContext::class)->render($this->user));
        $this->assertSame([], app(ProgressionService::class)->recommendFor($this->user, 'Bench Press')->supportingSessions);
        $this->assertSame([], app(GetRecentWorkoutsTool::class)->execute([], $this->user));

        $builder = app(FitnessContextBuilder::class);
        $this->assertStringNotContainsString('Bench Press', $builder->toPromptText($builder->build($this->user, 'what did I do?')));
    }

    public function test_it_is_not_a_load_baseline(): void
    {
        $result = app(PlanLoadGuard::class)->withoutUnbaselinedLoads($this->user, 'create_workout_plan', [
            'planned_date' => $this->user->localToday(),
            'exercises' => [['exercise_name' => 'Bench Press', 'planned_weight_kg' => 200]],
        ], false, []);

        $this->assertNull($result['arguments']['exercises'][0]['planned_weight_kg'] ?? null);
    }
}
