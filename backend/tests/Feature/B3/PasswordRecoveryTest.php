<?php

namespace Tests\Feature\B3;

use App\Models\User;
use App\Notifications\PasswordResetNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** R4 / A4: password recovery. */
class PasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.recovery.enabled' => true]);
    }

    private function ask(string $email, string $ip = '198.51.100.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/auth/forgot-password', ['email' => $email]);
    }

    /** Asks for a link and returns its token, read from the notification that would have been emailed. */
    private function tokenFor(User $user): string
    {
        Notification::fake();
        $this->ask($user->email)->assertStatus(202);

        $token = null;
        Notification::assertSentTo($user, PasswordResetNotification::class, function (PasswordResetNotification $n) use ($user, &$token) {
            parse_str((string) parse_url($n->url($user), PHP_URL_FRAGMENT), $parts);
            $token = $parts['token'];

            return true;
        });

        return $token;
    }

    private function reset(string $email, string $token, string $password = 'a-brand-new-password')
    {
        return $this->postJson('/api/auth/reset-password', [
            'email' => $email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password,
        ]);
    }

    public function test_it_says_so_when_recovery_is_off(): void
    {
        config(['auth.recovery.enabled' => false]);

        $this->ask('someone@example.com')->assertStatus(503)->assertJsonPath('code', 'password_recovery_unavailable');
    }

    public function test_production_with_a_log_mailer_is_unavailable_rather_than_leaking_tokens_to_the_log(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['mail.default' => 'log']);

        $this->ask('someone@example.com')->assertStatus(503);

        config(['mail.default' => 'smtp']);
        $this->ask('someone@example.com')->assertStatus(202);
    }

    public function test_the_answer_is_identical_for_an_existing_and_an_unknown_account(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'real@example.com']);

        $real = $this->ask('real@example.com');
        $ghost = $this->ask('ghost@example.com', '198.51.100.2');

        $this->assertSame($real->status(), $ghost->status());
        $this->assertSame($real->json(), $ghost->json());
        Notification::assertSentTo($user, PasswordResetNotification::class);
        Notification::assertCount(1);
    }

    public function test_the_per_account_cap_is_silent(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'real@example.com']);
        $accepted = [];
        Log::listen(function ($event) use (&$accepted) {
            if ($event->message === 'password_reset.requested') {
                $accepted[] = $event->context['accepted'];
            }
        });

        $answers = [];
        foreach (range(1, 5) as $i) {
            // Different clients, so only the per-account cap can apply.
            $answers[] = $this->ask('real@example.com', "198.51.100.{$i}")->json();
            // Past the broker's own one-a-minute pause, so only the per-account hourly cap decides.
            $this->travel(61)->seconds();
        }

        $this->assertCount(1, array_unique(array_map('json_encode', $answers)));
        // (Counted from the event, not the mail: a test app keeps its after-response callbacks between requests.)
        $this->assertSame([true, true, true, false, false], $accepted);
    }

    public function test_the_link_carries_the_token_in_the_fragment_and_is_localised(): void
    {
        $user = User::factory()->create(['email' => 'real@example.com', 'name' => 'Ana', 'locale' => 'es']);
        $notification = new PasswordResetNotification('tok123');

        $mail = $notification->toMail($user);

        $this->assertStringContainsString('#token=tok123', $notification->url($user));
        $this->assertStringNotContainsString('?', $notification->url($user));
        $this->assertSame('Restablece tu contraseña de Fitness Companion', $mail->subject);
        $this->assertSame('Hola, Ana:', $mail->greeting);
        $this->assertStringContainsString('60 minutos', implode(' ', $mail->outroLines));
    }

    public function test_a_reset_works_once_and_signs_out_every_session(): void
    {
        $user = User::factory()->create(['email' => 'real@example.com', 'password' => Hash::make('old-password-1')]);
        $user->createToken('phone');
        $user->createToken('laptop');
        $token = $this->tokenFor($user);

        $this->reset('real@example.com', $token)->assertOk();

        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/api/auth/login', ['email' => 'real@example.com', 'password' => 'old-password-1'])->assertStatus(422);
        $this->postJson('/api/auth/login', ['email' => 'real@example.com', 'password' => 'a-brand-new-password'])->assertOk();

        // The same link a second time.
        $this->reset('real@example.com', $token, 'another-new-password')->assertStatus(422)->assertJsonPath('code', 'invalid_reset_token');
    }

    public function test_a_reset_link_expires(): void
    {
        $user = User::factory()->create(['email' => 'real@example.com']);
        $token = $this->tokenFor($user);

        $this->travel(61)->minutes();

        $this->reset('real@example.com', $token)->assertStatus(422)->assertJsonPath('code', 'invalid_reset_token');
    }

    public function test_wrong_token_and_unknown_email_get_the_same_refusal(): void
    {
        $user = User::factory()->create(['email' => 'real@example.com']);
        $this->tokenFor($user);

        $wrong = $this->reset('real@example.com', 'not-the-token');
        $ghost = $this->reset('ghost@example.com', 'not-the-token');

        $wrong->assertStatus(422);
        $this->assertSame($wrong->json(), $ghost->json());
    }

    public function test_a_weak_or_mismatched_password_is_refused_without_using_up_the_link(): void
    {
        $user = User::factory()->create(['email' => 'real@example.com']);
        $token = $this->tokenFor($user);

        $this->postJson('/api/auth/reset-password', ['email' => $user->email, 'token' => $token, 'password' => 'short', 'password_confirmation' => 'short'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/auth/reset-password', ['email' => $user->email, 'token' => $token, 'password' => 'long-enough-1', 'password_confirmation' => 'different-1'])->assertStatus(422);

        $this->reset($user->email, $token)->assertOk();
    }

    public function test_reset_attempts_are_limited(): void
    {
        foreach (range(1, 10) as $i) {
            $this->reset('real@example.com', 'guess'.$i)->assertStatus(422);
        }

        $this->reset('real@example.com', 'guess11')->assertStatus(429);
    }

    public function test_neither_the_token_nor_the_passwords_reach_the_log(): void
    {
        $lines = [];
        Log::listen(function ($event) use (&$lines) {
            $lines[] = $event->message.' '.json_encode($event->context);
        });

        $user = User::factory()->create(['email' => 'real@example.com']);
        $token = $this->tokenFor($user);
        $this->reset('real@example.com', $token, 'Sup3r-secret-new-pass')->assertOk();

        $log = implode("\n", $lines);
        $this->assertStringContainsString('password_reset.requested', $log);
        $this->assertStringContainsString('password_reset.completed', $log);
        $this->assertStringNotContainsString($token, $log);
        $this->assertStringNotContainsString('Sup3r-secret-new-pass', $log);
        $this->assertStringNotContainsString('real@example.com', $log);
    }

    public function test_a_mail_failure_does_not_change_the_answer(): void
    {
        User::factory()->create(['email' => 'real@example.com']);
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('smtp down real@example.com'));
        $lines = [];
        Log::listen(function ($event) use (&$lines) {
            $lines[] = $event->message.' '.json_encode($event->context);
        });

        $this->ask('real@example.com')->assertStatus(202);

        $this->assertStringContainsString('password_reset.mail_failed', implode("\n", $lines));
        $this->assertStringNotContainsString('real@example.com', implode("\n", $lines));
    }
}
