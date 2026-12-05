<?php

use App\Http\Controllers\Goodman\LegacyEndpointController;
use App\Http\Middleware\VerifyGoodmanApiToken;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: static function (): void {
            Route::middleware('api')->match(['GET', 'POST'], '/goodman_bot.php',
                LegacyEndpointController::class);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prependToPriorityList(SubstituteBindings::class, VerifyGoodmanApiToken::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
