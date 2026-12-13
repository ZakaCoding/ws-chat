<?php

namespace App\Http\Middleware;

use App\Services\WorkDeskIdentity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateWorkDeskGuest
{
    public function __construct(private WorkDeskIdentity $identities) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $identity = $this->identities->fromToken($request->bearerToken());

        if ($identity === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $request->attributes->set('work_desk_identity', $identity);

        return $next($request);
    }
}
