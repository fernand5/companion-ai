<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\AdherenceController;
use App\Http\Controllers\Api\AgeConfirmationController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CoachController;
use App\Http\Controllers\Api\ConsentController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExerciseHistoryController;
use App\Http\Controllers\Api\ExerciseImageController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\LegalController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\PasswordRecoveryController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ProgressController;
use App\Http\Controllers\Api\ProgressionController;
use App\Http\Controllers\Api\RecoveryCheckinController;
use App\Http\Controllers\Api\ScheduleController;
use App\Http\Controllers\Api\WeeklyPlanController;
use App\Http\Controllers\Api\WeightController;
use App\Http\Controllers\Api\WorkoutController;
use App\Http\Controllers\Api\WorkoutPlanController;
use App\Http\Middleware\EnsureApplicationKeyIsUsable;
use Illuminate\Support\Facades\Route;

Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:auth-register');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
// For an uptime check: the database is reachable and the schema is migrated. Public, content-free.
Route::get('/health', [HealthController::class, 'show'])->middleware('throttle:120,1');

// The notices are readable before anyone signs up.
Route::get('/legal', [LegalController::class, 'index'])->middleware('throttle:60,1');
Route::get('/legal/{document}', [LegalController::class, 'show'])->middleware('throttle:60,1');
Route::post('/auth/forgot-password', [PasswordRecoveryController::class, 'forgot'])->middleware('throttle:password-forgot');
Route::post('/auth/reset-password', [PasswordRecoveryController::class, 'reset'])->middleware('throttle:password-reset');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/me/consents', [ConsentController::class, 'index']);
    Route::post('/me/consents', [ConsentController::class, 'store'])->middleware('throttle:30,1');
    Route::post('/me/age-confirmation', [AgeConfirmationController::class, 'store'])->middleware('throttle:account-sensitive');
    Route::delete('/me', [AccountController::class, 'destroy'])->middleware('throttle:account-sensitive');
    Route::put('/me/locale', [AuthController::class, 'updateLocale'])->middleware('throttle:30,1');

    Route::post('/onboarding/progress', [OnboardingController::class, 'progress']);
    Route::post('/onboarding/complete', [OnboardingController::class, 'complete']);
    Route::post('/onboarding/skip', [OnboardingController::class, 'skip']);

    Route::get('/profile', [ProfileController::class, 'show']);
    Route::put('/profile', [ProfileController::class, 'update']);

    Route::get('/schedule', [ScheduleController::class, 'index']);
    Route::post('/schedule', [ScheduleController::class, 'store']);
    Route::put('/schedule/{schedule}', [ScheduleController::class, 'update']);
    Route::delete('/schedule/{schedule}', [ScheduleController::class, 'destroy']);

    Route::get('/activity', [ActivityController::class, 'index']);
    Route::post('/activity', [ActivityController::class, 'store']);
    Route::get('/activity/{activity}', [ActivityController::class, 'show']);
    Route::put('/activity/{activity}', [ActivityController::class, 'update']);
    Route::delete('/activity/{activity}', [ActivityController::class, 'destroy'])->whereNumber('activity');

    Route::get('/workouts', [WorkoutController::class, 'index']);
    Route::post('/workouts', [WorkoutController::class, 'store']);
    // Removing a workout voids it (kept, ignored everywhere). The review list holds workouts that still count
    // but lost their History entry to the old delete; only the owner decides what happens to them.
    Route::get('/workouts/unlisted', [WorkoutController::class, 'unlisted']);
    Route::get('/workouts/removed', [WorkoutController::class, 'removed']);
    Route::post('/workouts/{session}/restore', [WorkoutController::class, 'restore'])->whereNumber('session');
    Route::post('/workouts/{session}/listing', [WorkoutController::class, 'listAgain'])->whereNumber('session');
    Route::delete('/workouts/{session}', [WorkoutController::class, 'destroy'])->whereNumber('session');

    Route::get('/weight', [WeightController::class, 'index']);
    Route::post('/weight', [WeightController::class, 'store']);

    Route::get('/workout-plans', [WorkoutPlanController::class, 'index']);
    Route::post('/workout-plans', [WorkoutPlanController::class, 'store']);
    Route::patch('/workout-plans/{plan}/exercises/{exercise}', [WorkoutPlanController::class, 'updateExercise']);
    Route::put('/workout-plans/{plan}/exercises/{exercise}/performance', [WorkoutPlanController::class, 'recordPerformance']);
    Route::delete('/workout-plans/{plan}/exercises/{exercise}/draft', [WorkoutPlanController::class, 'discardDraft']);
    Route::get('/exercises/{exercise}/history', [ExerciseHistoryController::class, 'show']);

    // Calculated progression recommendations, and the user's explicit approval of one. Nothing here
    // calls the AI; approval takes only the sealed proposal the server issued. They have their own
    // named rate limits (see AppServiceProvider), so reviewing suggestions never touches the chat
    // budget, and they answer 503 rather than fail if APP_KEY cannot seal a proposal.
    Route::middleware(EnsureApplicationKeyIsUsable::class)->group(function () {
        Route::get('/progression/recommendations', [ProgressionController::class, 'index'])->middleware('throttle:progression-read');
        Route::post('/progression/approvals', [ProgressionController::class, 'approve'])->middleware('throttle:progression-decision');
        Route::post('/progression/rejections', [ProgressionController::class, 'reject'])->middleware('throttle:progression-decision');
    });
    // May start an AI image generation (paid), so it is throttled; polling shares this budget.
    Route::post('/workout-plans/{plan}/exercises/{exercise}/image', [ExerciseImageController::class, 'store'])
        ->middleware('throttle:60,1');

    Route::get('/recovery-checkins', [RecoveryCheckinController::class, 'index']);
    Route::post('/recovery-checkins', [RecoveryCheckinController::class, 'store']);

    // Same shared-AI-capacity reasoning as the chat message throttle below —
    // each call can trigger several sequential Gemini calls.
    Route::get('/weekly-plan/overview', [WeeklyPlanController::class, 'overview']);
    Route::post('/weekly-plan/generate', [WeeklyPlanController::class, 'generate'])->middleware('throttle:10,1');
    Route::post('/weekly-plan/adapt', [WeeklyPlanController::class, 'adapt'])->middleware('throttle:10,1');

    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::post('/conversations', [ConversationController::class, 'store']);
    Route::get('/conversations/{conversation}/messages', [ConversationController::class, 'messages']);
    // Each message can trigger several sequential Gemini calls (the tool-calling
    // loop), and the AI provider's free-tier request capacity is shared across
    // every beta user — this caps a single confused/retrying user from being
    // able to exhaust it for everyone else.
    Route::post('/conversations/{conversation}/messages', [ConversationController::class, 'sendMessage'])
        ->middleware('throttle:10,1');

    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::get('/progress', [ProgressController::class, 'index']);
    Route::get('/adherence', [AdherenceController::class, 'index']);
    Route::get('/coach/weekly-summary', [CoachController::class, 'weeklySummary']);
});
