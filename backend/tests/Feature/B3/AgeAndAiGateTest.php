<?php

namespace Tests\Feature\B3;

use App\Models\Conversation;
use App\Models\FitnessProfile;
use App\Models\User;
use App\Models\WorkoutPlan;
use App\Models\WorkoutPlanExercise;
use App\Services\Ai\AiEligibility;
use App\Services\Ai\AiNotPermittedException;
use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\Contracts\ImageGenerator;
use App\Services\Ai\DTOs\AiResponse;
use App\Services\Ai\GeminiProvider;
use App\Services\Ai\GuardedAiProvider;
use App\Services\Ai\GuardedImageGenerator;
use App\Services\Fitness\ExerciseImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeAiProvider;
use Tests\Support\FakeImageGenerator;
use Tests\Support\Registration;
use Tests\TestCase;

/** R5, R6 / A5, A6: who may register, and who may reach the AI provider, at every entry point. */
class AgeAndAiGateTest extends TestCase
{
    use RefreshDatabase;

    private FakeAiProvider $provider;

    private FakeImageGenerator $images;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai.api_key' => 'test-key']);
        $this->provider = new FakeAiProvider;
        $this->images = new FakeImageGenerator;
        $this->app->instance(AiProvider::class, $this->provider);
        $this->app->instance(ImageGenerator::class, $this->images);
        config(['filesystems.disks.'.ExerciseImageService::DISK => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/'.ExerciseImageService::DISK)]]);
        Storage::fake(ExerciseImageService::DISK);
    }

    /** @return array<string, array{0: string}> */
    public static function blockedAccounts(): array
    {
        return [
            'never said how old' => ['unconfirmed'],
            'restricted minor' => ['minor'],
            'supervised child' => ['child'],
            'profile says under 18' => ['profile12'],
            'has not accepted the AI notice' => ['notice'],
        ];
    }

    private function accountOf(string $kind): User
    {
        $user = match ($kind) {
            'unconfirmed' => User::factory()->ageUnconfirmed()->create(),
            'minor' => User::factory()->restrictedMinor()->create(),
            'child' => User::factory()->supervisedChild()->create(),
            'notice' => User::factory()->withoutAcknowledgements()->create(),
            default => User::factory()->create(),
        };

        if ($kind === 'profile12') {
            FitnessProfile::create(['user_id' => $user->id, 'age' => 12]);
        }

        return $user;
    }

    private function conversation(User $user): Conversation
    {
        return Conversation::create(['user_id' => $user->id, 'title' => 'Chat']);
    }

    private function assertNoModelWasReached(): void
    {
        $this->assertSame([], $this->provider->calls, 'The AI provider must not be called.');
        $this->assertSame([], $this->images->prompts, 'The image provider must not be called.');
    }

    // ---- every entry point, every blocked kind of account -----------------------------------------------------

    /** @dataProvider blockedAccounts */
    #[DataProvider('blockedAccounts')]
    public function test_coach_chat_is_refused_and_nothing_is_sent_or_stored(string $kind): void
    {
        $user = $this->accountOf($kind);
        $conversation = $this->conversation($user);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/conversations/{$conversation->id}/messages", ['content' => 'Plan my week'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ai_not_permitted');

        $this->assertNoModelWasReached();
        $this->assertSame(0, $conversation->messages()->count(), 'The message is not even stored.');
    }

    #[DataProvider('blockedAccounts')]
    public function test_the_dashboard_recommendation_is_not_generated_or_served_from_cache(string $kind): void
    {
        $user = $this->accountOf($kind);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/dashboard')->assertOk();

        $this->assertNull($response->json('coach_recommendation'));
        $this->assertStringStartsWith('account_', $response->json('coach_recommendation_unavailable_reason'));
        $this->assertNoModelWasReached();
    }

    public function test_a_blocked_account_is_told_so_even_when_no_provider_key_is_configured(): void
    {
        config(['ai.api_key' => null]);
        $child = $this->accountOf('child');
        $adult = $this->accountOf('adult');

        $this->actingAs($child, 'sanctum')->getJson('/api/dashboard')->assertJsonPath('coach_recommendation_unavailable_reason', 'account_restricted');
        $this->actingAs($adult, 'sanctum')->getJson('/api/dashboard')->assertJsonPath('coach_recommendation_unavailable_reason', 'not_configured');
    }

    #[DataProvider('blockedAccounts')]
    public function test_weekly_planning_and_adaptation_are_refused(string $kind): void
    {
        $user = $this->accountOf($kind);

        $this->actingAs($user, 'sanctum')->postJson('/api/weekly-plan/generate')->assertForbidden()->assertJsonPath('code', 'ai_not_permitted');
        $this->actingAs($user, 'sanctum')->postJson('/api/weekly-plan/adapt', ['input' => 'Make it easier'])->assertForbidden();

        $this->assertNoModelWasReached();
    }

    #[DataProvider('blockedAccounts')]
    public function test_the_weekly_recap_is_refused(string $kind): void
    {
        $user = $this->accountOf($kind);

        $this->actingAs($user, 'sanctum')->getJson('/api/coach/weekly-summary')->assertForbidden()->assertJsonPath('code', 'ai_not_permitted');

        $this->assertNoModelWasReached();
    }

    #[DataProvider('blockedAccounts')]
    public function test_exercise_demonstration_images_are_not_generated(string $kind): void
    {
        $user = $this->accountOf($kind);
        $plan = WorkoutPlan::factory()->for($user)->create();
        $exercise = WorkoutPlanExercise::factory()->for($plan, 'workoutPlan')->create(['exercise_name' => 'Goblet Squat']);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/workout-plans/{$plan->id}/exercises/{$exercise->id}/image")
            ->assertForbidden();

        $this->assertNoModelWasReached();
        $this->assertDatabaseCount('exercise_images', 0);
    }

    public function test_an_adult_who_acknowledged_the_notice_reaches_the_model(): void
    {
        $user = $this->accountOf('adult');
        $conversation = $this->conversation($user);
        $this->provider->queue(new AiResponse(text: 'Hello'));

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/conversations/{$conversation->id}/messages", ['content' => 'Hi'])
            ->assertCreated();

        $this->assertCount(1, $this->provider->calls);
    }

    public function test_a_new_notice_version_closes_the_door_until_it_is_accepted_again(): void
    {
        $user = $this->accountOf('adult');
        $conversation = $this->conversation($user);
        config(['legal.documents.ai_notice.version' => '2027-01-01.v2']);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/conversations/{$conversation->id}/messages", ['content' => 'Hi'])
            ->assertForbidden()
            ->assertJsonPath('reason', 'notice_not_accepted');

        $this->actingAs($user, 'sanctum')->postJson('/api/me/consents', ['documents' => ['ai_notice' => '2027-01-01.v2']])->assertOk();
        $this->provider->queue(new AiResponse(text: 'Hello'));
        $this->actingAs($user->fresh(), 'sanctum')
            ->postJson("/api/conversations/{$conversation->id}/messages", ['content' => 'Hi'])
            ->assertCreated();
    }

    public function test_the_refusal_is_worded_in_the_account_language(): void
    {
        $user = User::factory()->supervisedChild()->create(['locale' => 'es']);
        $conversation = $this->conversation($user);

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/conversations/{$conversation->id}/messages", ['content' => 'Hola'])
            ->assertForbidden()
            ->assertJsonPath('message', 'El coach de IA no está disponible para esta cuenta.')
            ->assertJsonPath('reason', 'restricted');
    }

    // ---- what a blocked account keeps ---------------------------------------------------------------------------

    public function test_a_restricted_account_keeps_its_history_and_manual_logging(): void
    {
        $child = $this->accountOf('child');
        $conversation = $this->conversation($child);
        $conversation->messages()->create(['role' => 'user', 'content' => 'an old question']);

        $this->actingAs($child, 'sanctum')->getJson('/api/conversations')->assertOk();
        $this->actingAs($child, 'sanctum')->getJson("/api/conversations/{$conversation->id}/messages")->assertOk()->assertJsonCount(1);
        $this->actingAs($child, 'sanctum')->getJson('/api/workouts')->assertOk();
        $this->actingAs($child, 'sanctum')->postJson('/api/activity', ['type' => 'steps', 'metadata' => ['steps' => 4000]])->assertCreated();
        $this->actingAs($child, 'sanctum')->getJson('/api/me')->assertOk()
            ->assertJsonPath('ai_access.allowed', false)
            ->assertJsonPath('ai_access.reason', 'restricted');
        $this->assertNoModelWasReached();
    }

    public function test_another_account_is_not_blocked_by_a_childs_restriction(): void
    {
        $this->accountOf('child');
        $adult = $this->accountOf('adult');
        $conversation = $this->conversation($adult);
        $this->provider->queue(new AiResponse(text: 'Hello'));

        $this->actingAs($adult, 'sanctum')->postJson("/api/conversations/{$conversation->id}/messages", ['content' => 'Hi'])->assertCreated();
    }

    // ---- the provider itself ---------------------------------------------------------------------------------

    public function test_the_real_provider_refuses_to_call_out_unless_an_account_was_cleared(): void
    {
        Http::fake();
        $real = new GuardedAiProvider(new GeminiProvider('k', 'm'), app(AiEligibility::class));

        try {
            $real->chat([['role' => 'user', 'content' => 'hi']]);
            $this->fail('A call without clearance must be refused.');
        } catch (AiNotPermittedException) {
            // expected
        }

        Http::assertNothingSent();
    }

    public function test_the_guard_clears_only_the_account_that_passed_and_never_a_blocked_one(): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'ok']]]]]])]);
        $real = new GuardedAiProvider(new GeminiProvider('k', 'm'), $eligibility = app(AiEligibility::class));

        $eligibility->authorize($this->accountOf('adult'));
        try {
            $real->chat([['role' => 'user', 'content' => 'hi']]);
        } catch (\Throwable) {
            // The fake body may not parse; what matters is that the call was allowed to go out.
        }
        Http::assertSentCount(1);

        // A blocked account revokes any earlier clearance in the same request.
        try {
            $eligibility->authorize($this->accountOf('child'));
        } catch (AiNotPermittedException) {
        }
        $this->expectException(AiNotPermittedException::class);
        $real->chat([['role' => 'user', 'content' => 'again']]);
    }

    public function test_the_containers_own_bindings_are_wrapped_in_the_guard(): void
    {
        $fresh = $this->createApplication();

        $this->assertInstanceOf(GuardedAiProvider::class, $fresh->make(AiProvider::class));
        $this->assertInstanceOf(GuardedImageGenerator::class, $fresh->make(ImageGenerator::class));
    }

    // ---- registration ---------------------------------------------------------------------------------------

    private function register(array $override = [])
    {
        return $this->postJson('/api/auth/register', Registration::with($override + [
            'name' => 'Ana', 'email' => 'ana@example.com', 'password' => 'password123', 'password_confirmation' => 'password123',
        ]));
    }

    public function test_registration_records_an_adult_and_the_notices_accepted(): void
    {
        $this->register()->assertCreated()
            ->assertJsonPath('user.ai_access.allowed', true)
            ->assertJsonPath('user.onboarding.status', 'pending')
            ->assertJsonPath('user.pending_documents', []);

        $user = User::firstWhere('email', 'ana@example.com');
        $this->assertSame('adult', $user->ageStatus->status);
        $this->assertSame('registration', $user->ageStatus->source);
        $this->assertSame(['privacy', 'terms', 'ai_notice'] === [] ? [] : ['ai_notice', 'privacy', 'terms'], $user->consents()->orderBy('document')->pluck('document')->all());
    }

    public function test_registration_needs_the_adult_confirmation(): void
    {
        $this->register(['adult_confirmation' => false])->assertStatus(422)->assertJsonValidationErrors('adult_confirmation');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_registration_refuses_a_birth_year_under_18(): void
    {
        $this->register(['birth_year' => now()->year - 17])->assertStatus(422)->assertJsonValidationErrors('birth_year');
        $this->register(['birth_year' => now()->year - 8])->assertStatus(422);
        $this->assertDatabaseCount('users', 0);
        $this->register(['birth_year' => now()->year - 18])->assertCreated();
    }

    public function test_registration_needs_every_current_notice_and_the_version_that_was_shown(): void
    {
        $versions = Registration::with()['accepted_documents'];

        $this->register(['accepted_documents' => array_diff_key($versions, ['ai_notice' => 1])])->assertStatus(422)->assertJsonValidationErrors('accepted_documents');
        $this->register(['accepted_documents' => ['ai_notice' => 'an-old-version'] + $versions])->assertStatus(422);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('user_consents', 0);
    }

    public function test_a_failed_registration_leaves_no_partial_account(): void
    {
        $this->register(['email' => 'not-an-email'])->assertStatus(422);

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('account_age_statuses', 0);
    }

    // ---- existing accounts ----------------------------------------------------------------------------------

    public function test_an_existing_account_cannot_confirm_its_own_age_unless_the_operator_allows_it(): void
    {
        $child = $this->accountOf('unconfirmed');

        $this->actingAs($child, 'sanctum')
            ->postJson('/api/me/age-confirmation', ['adult_confirmation' => true, 'birth_year' => now()->year - 30])
            ->assertForbidden()
            ->assertJsonPath('code', 'age_confirmation_unavailable');

        $this->assertNull($child->fresh()->ageStatus);
        $this->actingAs($child, 'sanctum')->getJson('/api/me')->assertJsonPath('age_confirmation_available', false);
    }

    public function test_with_the_operators_switch_on_an_unconfirmed_account_can_confirm_but_a_restricted_one_never_can(): void
    {
        config(['ai.self_attestation_for_existing' => true]);
        $unconfirmed = $this->accountOf('unconfirmed');
        $child = $this->accountOf('child');

        $this->actingAs($unconfirmed, 'sanctum')->getJson('/api/me')->assertJsonPath('age_confirmation_available', true);
        $this->actingAs($unconfirmed, 'sanctum')->postJson('/api/me/age-confirmation', ['adult_confirmation' => true, 'birth_year' => now()->year - 5])->assertStatus(422);
        $this->actingAs($unconfirmed, 'sanctum')->postJson('/api/me/age-confirmation', ['adult_confirmation' => true, 'birth_year' => now()->year - 30])
            ->assertOk()->assertJsonPath('ai_access.allowed', true);

        $this->actingAs($child, 'sanctum')->postJson('/api/me/age-confirmation', ['adult_confirmation' => true, 'birth_year' => now()->year - 30])->assertForbidden();
        $this->assertSame('supervised_child', $child->fresh()->ageStatus->status);
    }

    public function test_the_operator_command_classifies_by_id_without_touching_the_account_or_its_records(): void
    {
        $child = User::factory()->ageUnconfirmed()->create();
        FitnessProfile::create(['user_id' => $child->id, 'age' => 30, 'primary_goal' => 'play']);
        $conversation = $this->conversation($child);
        $snapshot = fn () => [User::whereKey($child->id)->first()->getRawOriginal(), DB::table('conversations')->where('id', $conversation->id)->first()];
        $before = $snapshot();

        $this->artisan('accounts:age-status', ['user' => $child->id, 'status' => 'supervised_child'])->assertSuccessful();

        $this->assertSame('supervised_child', $child->fresh()->ageStatus->status);
        $this->assertEquals($before, $snapshot());
        $this->assertSame('play', FitnessProfile::where('user_id', $child->id)->value('primary_goal'));
        $this->assertSame(1, User::count());
    }

    public function test_a_restriction_is_lifted_only_on_purpose_and_the_command_rejects_bad_input(): void
    {
        $child = $this->accountOf('child');

        $this->artisan('accounts:age-status', ['user' => $child->id, 'status' => 'adult'])->assertFailed();
        $this->assertSame('supervised_child', $child->fresh()->ageStatus->status);

        $this->artisan('accounts:age-status', ['user' => $child->id, 'status' => 'adult', '--lift-restriction' => true])->assertSuccessful();
        $this->assertSame('adult', $child->fresh()->ageStatus->status);

        $this->artisan('accounts:age-status', ['user' => 99999, 'status' => 'adult'])->assertFailed();
        $this->artisan('accounts:age-status', ['user' => $child->id, 'status' => 'whatever'])->assertFailed();
    }

    public function test_profile_age_cannot_be_used_to_unblock_a_restricted_account(): void
    {
        $child = $this->accountOf('child');

        $this->actingAs($child, 'sanctum')->putJson('/api/profile', ['age' => 40])->assertSuccessful();

        $this->actingAs($child, 'sanctum')->getJson('/api/me')->assertJsonPath('ai_access.reason', 'restricted');
    }
}
