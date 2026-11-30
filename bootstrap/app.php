<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            \App\Http\Middleware\SecurityHeaders::class,
            \App\Http\Middleware\ConfigureCompanyMail::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            \App\Http\Middleware\CheckAccountStatus::class,
        ]);

        $middleware->alias([
            'role' => \App\Http\Middleware\CheckRole::class,
        ]);

        $middleware->redirectUsersTo('/panel/dashboard');
        $middleware->validateCsrfTokens(except: ['mercadopago/webhook/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash([
            'current_password',
            'password',
            'password_confirmation',
            'tarjeta_numero',
            'tarjeta_cvv',
        ]);

        // Evita modales negros de error (419, 403, 404, 500) en Inertia y muestra siempre un aviso amigable
        $exceptions->respond(function (Response $response, \Throwable $exception, \Illuminate\Http\Request $request) {
            $status = $response->getStatusCode();

            if ($status === 419) {
                return back()->with('error', 'La página expiró por inactividad. Por favor intenta nuevamente.');
            }

            if ($request->header('X-Inertia')) {
                if ($status === 403) {
                    $msg = trim($exception->getMessage());
                    return back()->with('error', $msg !== '' ? $msg : 'No tienes permisos para realizar esta acción.');
                }

                if ($status === 404) {
                    return back()->with('error', 'El registro solicitado no existe o ya fue eliminado.');
                }

                if ($status >= 500) {
                    if ($exception instanceof \Illuminate\Database\QueryException && (string) $exception->getCode() === '23000') {
                        return back()->with('error', 'No se puede completar la operación porque el registro tiene información relacionada en el sistema.');
                    }

                    return back()->with('error', 'Ocurrió un problema inesperado al procesar tu solicitud. Intenta nuevamente.');
                }
            }

            return $response;
        });
    })->create();
