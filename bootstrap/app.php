<?php

use App\Http\Middleware\AuthenticateConversationBroadcast;
use App\Http\Middleware\AuthenticateConversationGuest;
use App\Http\Middleware\AuthenticateOperator;
use App\Http\Middleware\AuthenticateWorkDeskGuest;
use App\Http\Middleware\UseOperatorCookie;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => [AuthenticateConversationBroadcast::class, 'throttle:broadcast-auth']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Rate limits key on the client IP. Behind Cloudflare + the host Caddy,
        // REMOTE_ADDR is the proxy, so trust only the listed proxy ranges
        // (empty = trust none) and read the client IP from X-Forwarded-For.
        $trustedProxies = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TRUSTED_PROXIES', '')),
        )));

        if ($trustedProxies !== []) {
            $middleware->trustProxies(
                at: $trustedProxies,
                headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
            );
        }

        // The Desk's session cookie becomes a bearer token before auth:sanctum runs.
        $middleware->api(prepend: [UseOperatorCookie::class]);

        $middleware->alias([
            'conversation.guest' => AuthenticateConversationGuest::class,
            'work.guest' => AuthenticateWorkDeskGuest::class,
            'operator' => AuthenticateOperator::class,
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
