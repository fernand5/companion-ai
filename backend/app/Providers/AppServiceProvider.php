<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        JsonResource::withoutWrapping();

        // Named limiters have their own counters (keyed by name AND user), unlike the plain
        // `throttle:N,M` form, whose counter is shared by every such route for the same user. Reviewing
        // progression suggestions therefore cannot use up the chat, weekly-plan or image budget, and
        // none of them can use up this one. Chat's own limit is unchanged (`throttle:10,1`).
        $byUser = fn (Request $request) => (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

        // Looking at the suggestions (the Weekly Plan screen asks once or twice per visit).
        RateLimiter::for('progression-read', fn (Request $request) => Limit::perMinute(30)->by($byUser($request)));

        // Accepting or keeping a suggestion: each one is a deliberate action, shared between the two.
        RateLimiter::for('progression-decision', fn (Request $request) => Limit::perMinute(20)->by($byUser($request)));

        $this->authenticationLimiters();
    }

    /**
     * Limits for the endpoints a stranger can reach. The client is `$request->ip()`, which is the real client
     * only when the forwarding header came from a trusted proxy (see TrustedProxies), so two people behind the
     * platform's load balancer are two buckets and a forged header from anywhere else counts for nothing.
     *
     * A per-account key always includes the client address, so a stranger cannot lock the real owner out by
     * hammering their email from elsewhere. Keys are hashes: no address or email is stored in the cache in clear.
     */
    private function authenticationLimiters(): void
    {
        $client = fn (Request $request): string => hash('sha256', 'ip|'.($request->ip() ?? 'unknown'));
        $account = fn (Request $request): string => hash('sha256', 'email|'.Str::lower(trim((string) $request->input('email'))));

        // A wrong password is a few tries per account from one place; a spray over many accounts is one bucket per client.
        RateLimiter::for('auth-login', fn (Request $request) => [
            Limit::perMinute(5)->by('login:'.$account($request).'|'.$client($request)),
            Limit::perMinute(30)->by('login-client:'.$client($request)),
        ]);

        RateLimiter::for('auth-register', fn (Request $request) => [
            Limit::perMinute(5)->by('register:'.$client($request)),
            Limit::perHour(30)->by('register-hour:'.$client($request)),
        ]);

        // Asking for a reset link. The per-account cap is applied silently inside the controller so a throttled and an
        // unthrottled answer look the same; this one only stops a client hammering the endpoint.
        RateLimiter::for('password-forgot', fn (Request $request) => [
            Limit::perMinute(5)->by('forgot:'.$client($request)),
            Limit::perHour(30)->by('forgot-hour:'.$client($request)),
        ]);

        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perMinute(10)->by('reset:'.$client($request)),
            Limit::perHour(10)->by('reset-account:'.$account($request).'|'.$client($request)),
        ]);

        // Anything that proves identity again for a signed-in user (deleting the account, accepting a notice).
        RateLimiter::for('account-sensitive', fn (Request $request) => [
            Limit::perMinute(5)->by('sensitive:'.(string) ($request->user()?->getAuthIdentifier() ?? $client($request))),
        ]);
    }
}
