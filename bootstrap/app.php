<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Cloudflare terminates TLS at its edge and cloudflared forwards to this app over plain
        // HTTP on loopback — trust only that hop's X-Forwarded-* headers so url()/redirect()
        // correctly know the original request was HTTPS, instead of generating http:// links.
        // The Cloudflare Tunnel reaches this app over loopback, so the client address and scheme come from the
        // X-Forwarded-For and X-Forwarded-Proto headers of that one proxy. X-Forwarded-Host is not trusted: the tunnel
        // sends the real Host, and a client could otherwise choose the host of every generated URL, emailed links included.
        $middleware->trustProxies(at: ['127.0.0.1'], headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);

        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->append(\App\Http\Middleware\LogMutation::class);

        $middleware->alias([
            'is_admin' => \App\Http\Middleware\IsAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
