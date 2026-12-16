<?php

namespace Tests\Feature\B3;

use App\Models\User;
use App\Support\TrustedProxies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** R2, R3 / A2, A3: who the client is behind a proxy, and who shares a limit. */
class ProxyAndThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TrustProxies::flushState();
        parent::tearDown();
    }

    private function trustPrivateNetwork(): void
    {
        TrustProxies::at(['PRIVATE_SUBNETS']);
        TrustProxies::withHeaders(TrustedProxies::headers());
    }

    /** One login attempt as seen by the app: the proxy is `$peer`, the claimed client is `$forwarded`. */
    private function attempt(string $peer, ?string $forwarded, string $email = 'nobody@example.com', string $password = 'wrong-password')
    {
        $headers = $forwarded ? ['X-Forwarded-For' => $forwarded] : [];

        return $this->withServerVariables(['REMOTE_ADDR' => $peer])
            ->postJson('/api/auth/login', ['email' => $email, 'password' => $password], $headers);
    }

    public function test_resolution_rules(): void
    {
        $this->assertNull(TrustedProxies::resolve(null, false));
        $this->assertSame(['PRIVATE_SUBNETS'], TrustedProxies::resolve(null, true));
        $this->assertNull(TrustedProxies::resolve('none', true));
        $this->assertNull(TrustedProxies::resolve('', true));
        $this->assertSame(['10.1.0.0/16', 'PRIVATE_SUBNETS'], TrustedProxies::resolve('10.1.0.0/16, private', false));
        // Trusting everybody would make the header client-controlled, so a star is refused.
        $this->assertSame(['PRIVATE_SUBNETS'], TrustedProxies::resolve('*', false));
        $this->assertSame(['PRIVATE_SUBNETS'], TrustedProxies::resolve('**', false));
    }

    public function test_behind_a_trusted_proxy_each_client_has_its_own_login_bucket(): void
    {
        $this->trustPrivateNetwork();

        // Client A burns its allowance of five wrong passwords for this account...
        foreach (range(1, 5) as $i) {
            $this->attempt('10.0.0.9', '203.0.113.10')->assertStatus(422);
        }
        $this->attempt('10.0.0.9', '203.0.113.10')->assertStatus(429);

        // ...and a different client behind the very same proxy is unaffected.
        $this->attempt('10.0.0.9', '203.0.113.11')->assertStatus(422);
    }

    public function test_without_a_trusted_proxy_the_peer_address_is_the_client_and_headers_are_ignored(): void
    {
        foreach (range(1, 5) as $i) {
            // A different forged address each time does not buy a fresh allowance.
            $this->attempt('198.51.100.7', '203.0.113.'.$i)->assertStatus(422);
        }

        $this->attempt('198.51.100.7', '203.0.113.99')->assertStatus(429);
        $this->attempt('198.51.100.8', null)->assertStatus(422);
    }

    public function test_a_spoofed_header_from_an_untrusted_peer_is_ignored_even_when_a_proxy_is_trusted(): void
    {
        $this->trustPrivateNetwork();

        foreach (range(1, 5) as $i) {
            $this->attempt('198.51.100.7', '203.0.113.'.$i)->assertStatus(422);
        }

        $this->attempt('198.51.100.7', '203.0.113.200')->assertStatus(429);
    }

    public function test_a_client_cannot_choose_its_address_by_prepending_to_the_header(): void
    {
        $this->trustPrivateNetwork();

        // The balancer appends the address it saw. Whatever the client wrote before it is not trusted.
        foreach (range(1, 5) as $i) {
            $this->attempt('10.0.0.9', "6.6.6.{$i}, 203.0.113.50")->assertStatus(422);
        }

        $this->attempt('10.0.0.9', '1.2.3.4, 203.0.113.50')->assertStatus(429);
    }

    public function test_one_account_is_not_locked_out_by_a_stranger_on_another_network(): void
    {
        $this->trustPrivateNetwork();
        $user = User::factory()->create(['email' => 'owner@example.com', 'password' => Hash::make('right-password')]);

        foreach (range(1, 6) as $i) {
            $this->attempt('10.0.0.9', '203.0.113.66', 'owner@example.com');
        }

        // The attacker is limited; the owner, from elsewhere, still signs in.
        $this->attempt('10.0.0.9', '203.0.113.66', 'owner@example.com')->assertStatus(429);
        $this->attempt('10.0.0.9', '203.0.113.77', 'owner@example.com', 'right-password')->assertOk();
        $this->assertNotNull($user->fresh());
    }

    public function test_one_client_spraying_many_accounts_is_limited_as_a_client(): void
    {
        $this->trustPrivateNetwork();

        foreach (range(1, 30) as $i) {
            $this->attempt('10.0.0.9', '203.0.113.90', "user{$i}@example.com")->assertStatus(422);
        }

        $this->attempt('10.0.0.9', '203.0.113.90', 'user31@example.com')->assertStatus(429);
    }

    public function test_unknown_and_known_accounts_get_the_same_answer(): void
    {
        User::factory()->create(['email' => 'known@example.com', 'password' => Hash::make('right-password')]);

        $known = $this->attempt('198.51.100.20', null, 'known@example.com');
        $unknown = $this->attempt('198.51.100.21', null, 'unknown@example.com');

        $known->assertStatus(422);
        $this->assertSame($known->json(), $unknown->json());
    }

    public function test_an_unknown_account_still_pays_for_a_hash_check(): void
    {
        Hash::spy();
        Hash::shouldReceive('make')->andReturn('$2y$04$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ0123');
        Hash::shouldReceive('check')->once()->andReturn(false);

        $this->attempt('198.51.100.30', null, 'ghost@example.com')->assertStatus(422);
    }

    public function test_registration_is_limited_per_client(): void
    {
        $this->trustPrivateNetwork();

        foreach (range(1, 5) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
                ->postJson('/api/auth/register', ['email' => 'not-an-email'], ['X-Forwarded-For' => '203.0.113.40'])
                ->assertStatus(422);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->postJson('/api/auth/register', ['email' => 'x'], ['X-Forwarded-For' => '203.0.113.40'])
            ->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->postJson('/api/auth/register', ['email' => 'x'], ['X-Forwarded-For' => '203.0.113.41'])
            ->assertStatus(422);
    }

    public function test_failures_and_throttling_are_logged_without_secrets(): void
    {
        $lines = [];
        Log::listen(function ($event) use (&$lines) {
            $lines[] = $event->message.' '.json_encode($event->context);
        });

        foreach (range(1, 6) as $i) {
            $this->attempt('198.51.100.50', null, 'Victim@Example.com', 'hunter2-secret');
        }

        $log = implode("\n", $lines);
        $this->assertStringContainsString('auth.login_failed', $log);
        $this->assertStringContainsString('rate_limit.exceeded', $log);
        $this->assertStringNotContainsString('hunter2-secret', $log);
        $this->assertStringNotContainsString('victim@example.com', strtolower($log));
        $this->assertStringNotContainsString('198.51.100.50', $log);
    }

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('x');
    }
}
