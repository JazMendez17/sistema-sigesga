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

        // Evita pantallas negras de error (419, 403, 404, 500) tanto en Inertia como al abrir enlaces directos (ej. desde WhatsApp)
        $exceptions->respond(function (Response $response, \Throwable $exception, \Illuminate\Http\Request $request) {
            $status = $response->getStatusCode();

            if ($status === 419) {
                return back()->with('error', 'La página expiró por inactividad. Por favor intenta nuevamente.');
            }

            if ($request->expectsJson() && !$request->header('X-Inertia')) {
                return $response;
            }

            $destinoFallback = auth()->check() ? redirect()->route('panel.dashboard') : redirect('/');

            if ($status === 403) {
                $msg = trim($exception->getMessage());
                $texto = $msg !== '' ? $msg : 'No tienes permisos para acceder a esta sección.';
                if (str_contains($request->path(), 'evaluar-servicio')) {
                    $texto = 'Esta evaluación solo está disponible iniciando sesión con la cuenta del cliente dueño del servicio.';
                }

                return $request->header('X-Inertia')
                    ? back()->with('error', $texto)
                    : $destinoFallback->with('error', $texto);
            }

            if ($status === 404 && ($request->header('X-Inertia') || str_starts_with($request->path(), 'panel/'))) {
                $texto = 'El registro o sección solicitada no existe o ya fue eliminada.';

                return $request->header('X-Inertia')
                    ? back()->with('error', $texto)
                    : $destinoFallback->with('error', $texto);
            }

            if ($status >= 500 && ($request->header('X-Inertia') || !config('app.debug'))) {
                $texto = ($exception instanceof \Illuminate\Database\QueryException && (string) $exception->getCode() === '23000')
                    ? 'No se puede completar la operación porque el registro tiene información relacionada en el sistema.'
                    : 'Ocurrió un problema inesperado al procesar tu solicitud. Intenta nuevamente.';

                return $request->header('X-Inertia')
                    ? back()->with('error', $texto)
                    : $destinoFallback->with('error', $texto);
            }

            return $response;
        });
    })->create();
