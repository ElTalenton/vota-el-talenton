<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The app is only ever reached through the Traefik edge proxy inside
        // the Docker network (nginx/php-fpm are never published to the host),
        // so the immediate proxy is always trusted infrastructure, not an
        // untrusted client-controlled hop. This is evaluated on every request
        // (not just once at boot), so it must not depend on env() directly -
        // that returns null once config is cached in production.
        $middleware->trustProxies(
            at: '*',
            headers: SymfonyRequest::HEADER_X_FORWARDED_FOR
                | SymfonyRequest::HEADER_X_FORWARDED_HOST
                | SymfonyRequest::HEADER_X_FORWARDED_PORT
                | SymfonyRequest::HEADER_X_FORWARDED_PROTO,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

if (getenv('APP_ENV') === 'testing' && getenv('VOTA_RELEVO_ISOLATED_TEST') === '1') {
    $app->useEnvironmentPath(__DIR__.'/../tests/Fixtures')->loadEnvironmentFrom('environment.empty');
}

return $app;
