<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        \App\Modules\Results\Commands\AuditElectionResultIntegrity::class,
    ])
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectGuestsTo(fn (Request $request) =>
            $request->is('api/*') ? null : '/login'
        );
        $middleware->alias([
            'device.bind' => \App\Modules\Authentication\Middleware\DeviceBindingMiddleware::class,
            'active.state' => \App\Modules\Authentication\Middleware\ResolveActiveState::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn ($request, $exception) =>
            $request->is('api/*') || $request->expectsJson()
        );
    })->create();
