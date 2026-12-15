<?php

namespace App\Http\Middleware;

use App\Support\OperatorCookie;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the Desk authenticate with its HttpOnly session cookie instead of a
 * bearer header. Runs before auth:sanctum on /api/operator/* only.
 *
 * Cookies ride along on any request the browser makes, so a cookie request
 * must also prove it came from the Desk: it needs the X-Requested-With header
 * (which forces a CORS preflight, and CORS admits only the listed origins), and
 * an Origin, when it has one, from that same list. A request that brings its
 * own Authorization header is left alone.
 */
class UseOperatorCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->cookies->get(OperatorCookie::name());

        if (! is_string($token) || $token === '' || $request->headers->has('Authorization')
            || ! $request->is('api/operator/*') || $request->is('api/operator/auth/login')) {
            return $next($request);
        }

        // Browsers send Origin on every cross-origin request; only a same-origin
        // GET may come without one, and that is not cross-site.
        $origin = $request->header('Origin');
        $origins = (array) config('cors.allowed_origins', []);
        if ($request->header('X-Requested-With') !== 'XMLHttpRequest'
            || ($origin !== null && ! in_array($origin, $origins, true))) {
            return response()->json(['message' => 'Cross-site request refused.'], 403);
        }

        $request->headers->set('Authorization', 'Bearer '.$token);
        $request->attributes->set('operator_cookie', true);

        return $next($request);
    }
}
