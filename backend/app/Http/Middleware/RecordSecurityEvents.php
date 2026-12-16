<?php

namespace App\Http\Middleware;

use App\Support\OpsLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes one line when a request is refused for a security reason the operator should be able to see: a rate limit
 * was hit, or a bearer token was rejected. Nothing from the request body or the Authorization header is recorded.
 */
class RecordSecurityEvents
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $status = $response->getStatusCode();

        if ($status === 429) {
            OpsLog::event('rate_limit.exceeded', [
                'route' => $request->route()?->getName() ?? $request->route()?->uri() ?? $request->path(),
                'method' => $request->method(),
                'client' => OpsLog::clientTag($request),
                'user_id' => $request->user()?->getAuthIdentifier(),
                'retry_after' => (int) $response->headers->get('Retry-After', 0),
            ], 'warning');
        } elseif ($status === 401 && $request->bearerToken() !== null) {
            OpsLog::event('auth.token_rejected', [
                'route' => $request->route()?->uri() ?? $request->path(),
                'client' => OpsLog::clientTag($request),
            ], 'warning');
        }

        return $response;
    }
}
