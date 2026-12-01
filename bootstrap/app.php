<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(\App\Http\Middleware\CorsMiddleware::class);

        // Railway pasa las peticiones por un proxy: confiar en él para que
        // $request->ip() sea la IP real del usuario (auditoría y throttle).
        $middleware->trustProxies(at: '*');
        
        // Registrar el middleware de verificación de token
        $middleware->alias([
        'verificar.token' => \App\Http\Middleware\VerificarToken::class,
    ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
    $exceptions->shouldRenderJsonWhen(function ($request, $e) {
        return $request->is('api/*');
    });
    })->create();