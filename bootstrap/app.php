<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['admin_password']);
        $exceptions->render(function (ValidationException $exception, Request $request) {
            if ($request->routeIs('admin.*')) {
                // Protected reads use POST; failed forms return to the GET management screen.
                $exception->redirectTo(route('admin.users.index'));
            }
            if ($request->routeIs('password.update')) {
                $exception->redirectTo(route('password.change'));
            }
        });
    })->create();
