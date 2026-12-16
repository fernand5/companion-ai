<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Services\Ai\Authorization\GuardedToolExecutor;
use App\Services\Ai\Authorization\ToolAuthorization;
use App\Services\Ai\Authorization\ToolCapability;
use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\Notices\NoticeText;
use App\Services\Fitness\WeeklyPlanService;
use App\Support\ModelFacingLocale;
use Illuminate\Support\Facades\Log;

/**
 * A non-conversational, one-shot AI decision: does this one input change the
 * user's current week's plan? Deliberately not a shared abstraction with
 * AiCoachService::generateReply() — this looks for exactly one terminal tool
 * call and treats "the model replied with plain text" as a valid, safe
 * terminal state ("no material change"), rather than always forcing a final
 * textual answer and persisting Conversation/Message rows like chat does.
 *
 * Only a fixed allow-list of tools is offered here — every read-only lookup
 * tool plus propose_weekly_plan_changes — never the general mutating tools
 * (create_workout_plan, log_activity, etc.), so this flow can't sidestep the
 * validated/transactional/week-scoped path the whole feature exists to
 * enforce. ToolRegistry::call() doesn't itself check what was offered, so
 * every tool call is also checked against this same allow-list before it's
 * ever executed, as defense in depth against a hallucinated call.
 */
class WeeklyPlanCoachService
{
    /** The Weekly Plan adaptation box: the user typed what changed, which authorizes replacing the days it affects. */
    public const ADAPT_ENDPOINT = ToolAuthorization::ENDPOINT_WEEKLY_ADAPT;

    /** "Generate my week": fills days that have no plan, and replaces nothing. */
    public const GENERATE_ENDPOINT = ToolAuthorization::ENDPOINT_WEEKLY_GENERATE;

    private const ALLOWED_READ_TOOLS = [
        'get_todays_plan',
        'get_upcoming_schedule',
        'get_recent_activity',
        'get_activity_for_date',
        'get_activity_history',
        'get_today_activity',
        'get_recent_workouts',
        'get_weight_history',
        'get_weekly_training_summary',
        'get_adherence_summary',
        'get_user_profile',
        'get_user_preferences',
    ];

    private const DECISION_TOOL = 'propose_weekly_plan_changes';

    public function __construct(
        private readonly AiProvider $aiProvider,
        private readonly AiEligibility $eligibility,
        private readonly GuardedToolExecutor $toolExecutor,
        private readonly FitnessContextBuilder $contextBuilder,
        private readonly SystemPromptBuilder $promptBuilder,
        private readonly WeeklyPlanService $weeklyPlanService,
    ) {}

    /**
     * @return array{
     *   applied: bool,
     *   explanation: string|null,
     *   decision_summary?: string,
     *   reasoning_factors?: string[],
     *   changes?: string[],
     *   skipped?: array<int, array{date: string, reason: string}>,
     *   cleared?: string[],
     *   error?: string,
     * }
     */
    public function run(User $user, string $instruction, string $endpoint = self::ADAPT_ENDPOINT): array
    {
        $this->eligibility->authorize($user);

        $startedAt = microtime(true);
        $latency = fn () => (int) round((microtime(true) - $startedAt) * 1000);

        try {
            $result = $this->decide($user, $instruction, $endpoint);
        } catch (AiProviderException $e) {
            Log::warning('weekly_plan.failed', [
                'user_id' => $user->id,
                'provider' => config('ai.provider'),
                'model' => config('ai.model'),
                'error_type' => $e->userFacingReason(),
                'status_code' => $e->statusCode,
                'latency_ms' => $latency(),
            ]);

            throw $e;
        }

        Log::info('weekly_plan.run', [
            'user_id' => $user->id,
            'provider' => config('ai.provider'),
            'model' => config('ai.model'),
            'applied' => $result['applied'],
            'changed_days' => count($result['changes'] ?? []),
            'skipped_days' => count($result['skipped'] ?? []),
            'tool_error' => isset($result['error']),
            'latency_ms' => $latency(),
        ]);

        return $result;
    }

    private function decide(User $user, string $instruction, string $endpoint): array
    {
        // Mirrors AiCoachService::respond() — the tool loop can make several
        // sequential Gemini calls, which can cumulatively exceed PHP's default
        // script execution limit. Sized for the longer per-call timeout below.
        set_time_limit(300);

        $words = NoticeText::for($user);

        $weekRange = $this->weeklyPlanService->weekRange($user);
        $context = $this->contextBuilder->build($user, $instruction, includeWeekPlan: true, weekRange: $weekRange);
        // The voice shapes only the wording of the explanation. The addendum below comes after it and
        // keeps its own rules (what may change, the load ceiling) exactly as before.
        $systemPrompt = $this->promptBuilder->build($this->contextBuilder->toPromptText($context), CoachingPreferences::forUser($user))
            .$this->promptBuilder->weeklyAdaptationAddendum();

        $allowedNames = [...self::ALLOWED_READ_TOOLS, self::DECISION_TOOL];
        // The user pressed a Weekly Plan button: that request is the authorization, and the
        // flow's own allow-list (above) still decides which tools exist in it. Only the adaptation box (they typed what
        // changed) may replace days that already have a plan; generating a week only fills days with nothing on them. The executor
        // adds the same load ceiling every AI plan write gets.
        $turn = $this->toolExecutor->begin(ToolAuthorization::userInvokedEndpoint($endpoint, ToolCapability::PlanAdapt));
        $tools = $turn->declarations($allowedNames);

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $instruction],
        ];

        $maxIterations = (int) config('ai.max_weekly_adaptation_iterations', 3);

        for ($i = 0; $i < $maxIterations; $i++) {
            $response = $this->aiProvider->chat($messages, $tools, ['timeout_seconds' => (int) config('ai.weekly_timeout', 90)]);

            if (! $response->hasToolCalls()) {
                $text = $response->text !== null && trim($response->text) !== ''
                    ? $response->text
                    : $words->weeklyNoChange();

                return ['applied' => false, 'explanation' => $text];
            }

            $messages[] = [
                'role' => 'assistant',
                'content' => $response->text,
                'tool_calls' => $response->toolCalls,
            ];

            foreach ($response->toolCalls as $toolCall) {
                if (! in_array($toolCall->name, $allowedNames, true)) {
                    $result = ['error' => "Tool {$toolCall->name} is not available in this flow."];
                } else {
                    $result = ModelFacingLocale::english(fn () => $turn->call($toolCall->name, $toolCall->arguments, $user));
                }

                if ($toolCall->name === self::DECISION_TOOL) {
                    return $this->presentDecision($result, $words->loadsLeftUnset($turn->loadsLeftUnsetNotice()));
                }

                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $toolCall->id,
                    'name' => $toolCall->name,
                    'content' => $result,
                ];
            }
        }

        return ['applied' => false, 'explanation' => $words->weeklyNotDetermined()];
    }

    private function presentDecision(mixed $result, ?string $unsetLoadsNotice = null): array
    {
        if (is_array($result) && array_key_exists('error', $result)) {
            return ['applied' => false, 'explanation' => null, 'error' => $result['error']];
        }

        // Both a "replace" and a "clear" are real, applied changes — only
        // "skipped" (already-completed day) means nothing actually happened.
        $changedDates = array_merge($result['applied'] ?? [], $result['cleared'] ?? []);

        return [
            'applied' => $changedDates !== [],
            'explanation' => $result['decision_summary'] ?? null,
            'decision_summary' => $result['decision_summary'] ?? null,
            'reasoning_factors' => $result['reasoning_factors'] ?? [],
            'changes' => $changedDates,
            'skipped' => $result['skipped'] ?? [],
            'cleared' => $result['cleared'] ?? [],
            // The application's own words about anything it would not take from the model (e.g. a starting weight with nothing to base it on).
            'notices' => $unsetLoadsNotice !== null ? [$unsetLoadsNotice] : [],
        ];
    }
}
