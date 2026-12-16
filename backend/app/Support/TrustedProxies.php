<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\Request;

/**
 * Which peers may tell the application who the real client is (X-Forwarded-For and friends).
 *
 * The client address feeds the rate limiters. Trusting nothing behind a proxy puts every user in the proxy's bucket;
 * trusting everybody lets any client invent an address and dodge the limits. So forwarding headers are honoured only when
 * the TCP peer is a configured proxy, and the proxy's own address is then skipped to reach the first untrusted hop.
 *
 *  - `TRUSTED_PROXIES` unset: in production, private address ranges (the platform's load balancer reaches the container
 *    over its private network); anywhere else, nobody.
 *  - `TRUSTED_PROXIES=none` (or empty string): nobody.
 *  - A comma-separated list of addresses or CIDR ranges, and/or `private`.
 *  - `*` is deliberately NOT understood as "everyone": it is refused and treated as `private`, because trusting every
 *    peer makes the header client-controlled.
 *
 * Whether Render's balancer arrives from a private address has not been verified in production (see qa notes).
 */
final class TrustedProxies
{
    /** What to hand to Laravel's TrustProxies::at(), or null to leave it unconfigured (nobody trusted). */
    public static function resolve(?string $configured, bool $production): ?array
    {
        if ($configured === null) {
            return $production ? ['PRIVATE_SUBNETS'] : null;
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $configured)), fn ($p) => $p !== ''));

        if ($parts === [] || in_array(strtolower($parts[0]), ['none', 'false', '0'], true)) {
            return null;
        }

        $resolved = [];

        foreach ($parts as $part) {
            $resolved[] = match (strtolower($part)) {
                'private', '*', '**' => 'PRIVATE_SUBNETS',
                default => $part,
            };
        }

        return array_values(array_unique($resolved));
    }

    /** Only the headers that identify the client and scheme. The Host header is never taken from a proxy. */
    public static function headers(): int
    {
        return Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO;
    }
}
