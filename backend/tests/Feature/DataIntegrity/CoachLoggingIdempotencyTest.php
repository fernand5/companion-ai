<?php

namespace Tests\Feature\DataIntegrity;

use App\Models\ActivityLog;
use App\Models\Conversation;
use App\Models\User;
use App\Models\WorkoutSession;
use App\Services\Ai\AiCoachService;
use App\Services\Ai\AiProviderException;
use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\DTOs\AiResponse;
use App\Services\Ai\DTOs\ToolCallRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeAiProvider;
use Tests\TestCase;

/** The coach's logging tools store what one message reports once, however often it is run (BUG-027). */
class CoachLoggingIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private const SAID = 'I just did bench press, 3 sets of 5 at 80 kg';

    private User $user;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        $this->conversation = $this->user->conversations()->create();
    }

    private function toolReply(array $extra = [], float $kg = 80, string $tool = 'log_workout'): AiResponse
    {
        $arguments = $tool === 'log_workout'
            ? ['exercises' => [['exercise_name' => 'Bench Press', 'sets' => 3, 'reps' => 5, 'weight_kg' => $kg]]] + $extra
            : ['type' => 'steps', 'metadata' => ['steps' => 6000]] + $extra;

        return new AiResponse(text: null, toolCalls: [new ToolCallRequest((string) Str::uuid(), $tool, $arguments)]);
    }

    private function provider(AiResponse ...$responses): FakeAiProvider
    {
        $fake = new FakeAiProvider;
        $fake->queue(...$responses);
        $this->app->instance(AiProvider::class, $fake);
        $this->app->forgetInstance(AiCoachService::class);

        return $fake;
    }

    private function send(?string $requestId, ?Conversation $conversation = null, string $content = self::SAID)
    {
        $conversation ??= $this->conversation;
        // The controller is cached per route in a test process; a fresh one reads the fake bound above.
        $this->app['router']->getRoutes()->getByAction('App\Http\Controllers\Api\ConversationController@sendMessage')?->flushController();

        return $this->postJson("/api/conversations/{$conversation->id}/messages", array_filter(['content' => $content, 'client_request_id' => $requestId]));
    }

    public function test_a_tool_called_twice_in_one_turn_stores_once(): void
    {
        $this->provider($this->toolReply(), $this->toolReply(['notes' => 'again, worded differently']), new AiResponse(text: 'Logged.'));

        $reply = $this->send((string) Str::uuid())->assertSuccessful();

        $this->assertSame(1, WorkoutSession::count());
        $this->assertSame(1, ActivityLog::count());
        $this->assertTrue($reply->json('meta.tool_calls.1.result.already_recorded'));
    }

    public function test_the_same_message_sent_again_after_a_lost_response_stores_once(): void
    {
        $id = (string) Str::uuid();
        $this->provider($this->toolReply(), new AiResponse(text: 'Logged.'), $this->toolReply(), new AiResponse(text: 'Already there.'));

        $this->send($id)->assertSuccessful();
        $this->send($id)->assertSuccessful();

        $this->assertSame(1, WorkoutSession::count());
    }

    public function test_a_turn_that_fails_after_saving_does_not_save_again_on_retry(): void
    {
        $first = $this->toolReply();
        $this->app->instance(AiProvider::class, new class($first) implements AiProvider
        {
            private int $calls = 0;

            public function __construct(private readonly AiResponse $first) {}

            public function chat(array $messages, array $tools = [], array $options = []): AiResponse
            {
                return ++$this->calls === 1 ? $this->first : throw new AiProviderException('down');
            }
        });
        $this->app->forgetInstance(AiCoachService::class);
        $id = (string) Str::uuid();

        $this->send($id)->assertStatus(503);
        $this->assertSame(1, WorkoutSession::count(), 'saved before the provider failed');
        $this->assertSame(0, $this->conversation->messages()->count());

        $this->provider($this->toolReply(), new AiResponse(text: 'Done.'));
        $this->send($id)->assertSuccessful();

        $this->assertSame(1, WorkoutSession::count());
    }

    public function test_without_a_client_id_a_repeated_call_still_stores_once(): void
    {
        $this->provider($this->toolReply(), $this->toolReply(), new AiResponse(text: 'Logged.'));

        $this->send(null)->assertSuccessful();

        $this->assertSame(1, WorkoutSession::count());
    }

    public function test_a_later_message_or_another_conversation_is_a_new_session(): void
    {
        $this->provider($this->toolReply(), new AiResponse(text: 'a'), $this->toolReply(), new AiResponse(text: 'b'), $this->toolReply(), new AiResponse(text: 'c'));
        $id = (string) Str::uuid();

        $this->send($id)->assertSuccessful();
        $this->send((string) Str::uuid())->assertSuccessful();
        $this->send($id, $this->user->conversations()->create())->assertSuccessful();

        $this->assertSame(3, WorkoutSession::count());
    }

    public function test_two_different_sessions_in_one_message_are_two_and_a_stated_repeat_is_too(): void
    {
        $this->provider($this->toolReply(), $this->toolReply([], 60), $this->toolReply(['occurrence' => 2]), new AiResponse(text: 'Three.'));

        $this->send((string) Str::uuid(), content: 'I did bench press twice at 80 kg and once at 60 kg, 3 sets of 5')->assertSuccessful();

        $this->assertSame(3, WorkoutSession::count());
    }

    public function test_the_model_cannot_choose_the_identity(): void
    {
        $chosen = (string) Str::uuid();
        $this->provider($this->toolReply(['client_request_id' => $chosen]), new AiResponse(text: 'ok'));

        $this->send((string) Str::uuid())->assertSuccessful();

        $this->assertNotSame($chosen, WorkoutSession::firstOrFail()->client_request_id);
    }

    public function test_an_activity_logged_twice_in_a_turn_is_one_entry(): void
    {
        $this->provider($this->toolReply(tool: 'log_activity'), $this->toolReply(tool: 'log_activity'), new AiResponse(text: 'ok'));

        $this->send((string) Str::uuid(), content: 'I walked 6000 steps today')->assertSuccessful();

        $this->assertSame(1, ActivityLog::count());
    }
}
