<?php

namespace Tests\Feature\B3;

use App\Models\Conversation;
use App\Models\FitnessProfile;
use App\Models\User;
use App\Models\WorkoutPlan;
use App\Models\WorkoutPlanExercise;
use App\Models\WorkoutSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** R8 / A8: account deletion. Not voiding. */
class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['account.deletion_enabled' => true]);
    }

    private function member(string $email = 'me@example.com'): User
    {
        return User::factory()->create(['email' => $email, 'password' => Hash::make('right-password')]);
    }

    /** Gives an account a row in every table that has a user_id, so deleting it must clear all of them. */
    private function populate(User $user): void
    {
        FitnessProfile::create(['user_id' => $user->id, 'age' => 30, 'primary_goal' => 'strength']);
        $conversation = Conversation::create(['user_id' => $user->id, 'title' => 'Chat']);
        $conversation->messages()->create(['role' => 'user', 'content' => 'hello']);
        $plan = WorkoutPlan::factory()->for($user)->create();
        WorkoutPlanExercise::factory()->for($plan, 'workoutPlan')->create();
        $this->actingAs($user, 'sanctum')->postJson('/api/activity', ['type' => 'steps', 'metadata' => ['steps' => 5000]])->assertCreated();
        $this->actingAs($user, 'sanctum')->postJson('/api/recovery-checkins', ['checkin_date' => now()->toDateString(), 'energy' => 3, 'soreness' => 2, 'motivation' => 4, 'perceived_difficulty' => 3])->assertSuccessful();
        $this->actingAs($user, 'sanctum')->postJson('/api/weight', ['weight_kg' => 70])->assertSuccessful();
        WorkoutSession::factory()->for($user)->create();
        $this->actingAs($user, 'sanctum')->postJson('/api/schedule', ['activity_type' => 'strength', 'day_of_week' => 1, 'start_time' => '07:00', 'expected_duration_minutes' => 45, 'intensity' => 'moderate'])->assertSuccessful();
        $user->fitnessMemories()->create(['content' => 'prefers mornings', 'category' => 'preference']);
        $user->createToken('second device');
        DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'x', 'created_at' => now()]);
    }

    /** @return array<string, int> table => rows that belong to the user, for every table with a user_id column */
    private function rowsOwnedBy(int $userId): array
    {
        $counts = [];

        foreach (Schema::getTables() as $table) {
            $name = $table['name'];

            if (Schema::hasColumn($name, 'user_id')) {
                $counts[$name] = DB::table($name)->where('user_id', $userId)->count();
            }
        }

        return $counts;
    }

    private function erase(User $user, array $body = [])
    {
        return $this->actingAs($user, 'sanctum')->deleteJson('/api/me', $body + ['password' => 'right-password', 'confirm' => true]);
    }

    public function test_it_is_off_unless_the_operator_enables_it(): void
    {
        config(['account.deletion_enabled' => false]);
        $user = $this->member();

        $this->erase($user)->assertStatus(503)->assertJsonPath('code', 'account_deletion_unavailable');

        $this->assertNotNull($user->fresh());
        $this->actingAs($user, 'sanctum')->getJson('/api/me')->assertJsonPath('features.account_deletion', false);
    }

    public function test_it_needs_the_password_and_an_explicit_confirmation(): void
    {
        $user = $this->member();

        $this->erase($user, ['password' => 'wrong-password'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->erase($user, ['confirm' => false])->assertStatus(422)->assertJsonValidationErrors('confirm');
        $this->actingAs($user, 'sanctum')->deleteJson('/api/me')->assertStatus(422);

        $this->assertNotNull($user->fresh());
    }

    public function test_it_removes_the_whole_account_and_nothing_of_anyone_else(): void
    {
        $me = $this->member('me@example.com');
        $other = $this->member('other@example.com');
        $this->populate($me);
        $this->populate($other);
        $beforeOther = $this->rowsOwnedBy($other->id);
        $this->assertGreaterThan(9, count(array_filter($this->rowsOwnedBy($me->id))), 'The fixture must really touch many tables.');

        $this->erase($me)->assertOk();

        $this->assertNull(User::find($me->id));
        $this->assertSame(array_fill_keys(array_keys($beforeOther), 0), $this->rowsOwnedBy($me->id), 'No table keeps anything of the deleted account.');
        $this->assertSame($beforeOther, $this->rowsOwnedBy($other->id), 'The other account is untouched.');
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $me->id)->count());
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', 'me@example.com')->count());
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', 'other@example.com')->count());
        $this->assertNotNull(User::find($other->id));
    }

    public function test_voided_records_go_with_the_account(): void
    {
        $me = $this->member();
        $session = WorkoutSession::factory()->for($me)->create();
        DB::table('workout_sessions')->where('id', $session->id)->update(['voided_at' => now()]);

        $this->erase($me)->assertOk();

        $this->assertSame(0, DB::table('workout_sessions')->where('user_id', $me->id)->count());
    }

    public function test_every_session_is_revoked(): void
    {
        $me = $this->member();
        $token = $me->createToken('phone')->plainTextToken;
        $me->createToken('laptop');

        $this->withHeader('Authorization', 'Bearer '.$token)->deleteJson('/api/me', ['password' => 'right-password', 'confirm' => true])->assertOk();
        // The same bearer token, on the same app instance, must no longer resolve to anyone.
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_a_restricted_account_cannot_delete_itself(): void
    {
        $child = User::factory()->supervisedChild()->create(['password' => Hash::make('right-password')]);
        $this->populate($child);

        $this->erase($child)->assertForbidden()->assertJsonPath('code', 'account_deletion_restricted');

        $this->assertNotNull($child->fresh());
        $this->assertGreaterThan(0, $this->rowsOwnedBy($child->id)['conversations']);
        $this->actingAs($child, 'sanctum')->getJson('/api/me')->assertJsonPath('features.account_deletion', false);
    }

    public function test_a_stranger_cannot_name_another_account(): void
    {
        $me = $this->member('me@example.com');
        $other = $this->member('other@example.com');

        // There is no id in the route; whatever the body claims, only the signed-in account is considered.
        $this->actingAs($me, 'sanctum')->deleteJson('/api/me', ['user_id' => $other->id, 'password' => 'right-password', 'confirm' => true])->assertOk();

        $this->assertNotNull($other->fresh());
        $this->assertNull(User::find($me->id));
    }

    public function test_it_requires_being_signed_in(): void
    {
        $this->deleteJson('/api/me', ['password' => 'x', 'confirm' => true])->assertUnauthorized();
    }

    public function test_repeated_wrong_passwords_are_limited(): void
    {
        $me = $this->member();

        foreach (range(1, 5) as $i) {
            $this->erase($me, ['password' => 'nope'])->assertStatus(422);
        }

        $this->erase($me)->assertStatus(429);
        $this->assertNotNull($me->fresh());
    }

    public function test_the_cached_recommendation_written_about_the_account_goes_too(): void
    {
        config(['cache.default' => 'database', 'cache.prefix' => 'pfx_']);
        $me = $this->member('me@example.com');
        $other = $this->member('other@example.com');
        $row = fn (int $id) => ['key' => 'pfx_dashboard_recommendation:'.$id.':2026-12-16:abc', 'value' => 's:5:"hello";', 'expiration' => now()->addDay()->timestamp];
        DB::table('cache')->insert([$row($me->id), $row($other->id)]);

        $this->erase($me)->assertOk();

        $this->assertSame(0, DB::table('cache')->where('key', 'like', '%dashboard_recommendation:'.$me->id.':%')->count());
        $this->assertSame(1, DB::table('cache')->where('key', 'like', '%dashboard_recommendation:'.$other->id.':%')->count());
    }

    public function test_the_message_is_worded_in_spanish_for_a_spanish_account(): void
    {
        $me = User::factory()->create(['locale' => 'es', 'password' => Hash::make('right-password')]);

        $this->erase($me, ['password' => 'bad'])->assertJsonPath('errors.password.0', 'Esa contraseña no es correcta.');
    }
}
