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
        // Telegram шлёт вебхуки без CSRF-токена — проверяем подлинность через
        // секретный заголовок X-Telegram-Bot-Api-Secret-Token в самом контроллере.
        // То же для вебхуков Руды — секрет передаётся в пути URL.
        $middleware->validateCsrfTokens(except: [
            'telegram/webhook',
            'play/vk/webhook',
            'ruda/webhook/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
