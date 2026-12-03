<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureUserHasRole::class,
            'sede.trabajo' => \App\Http\Middleware\EnsureSedeDeTrabajo::class,
            'transaccion' => \App\Http\Middleware\TransaccionEscritura::class,
        ]);
        // Cuenta desactivada o bloqueada: se corta también la sesión abierta (el bloqueo por intentos fallidos solo frena
        // ingresos nuevos)
        $middleware->web(append: [
            \App\Http\Middleware\EnsureAccountIsEnabled::class,
        ]);
        // Solo se atienden peticiones al dominio de APP_URL (y sus subdominios): con otro Host, el enlace de "¿Olvidaste tu
        // contraseña?" apuntaba a ese sitio (auditoría general, AG5). Laravel no lo aplica en local ni en las pruebas
        $middleware->trustHosts();
        // Las cabeceras de seguridad en toda respuesta, también las de error que arman otros middlewares (419, 404; ES20)
        $middleware->append(\App\Http\Middleware\CabecerasDeSeguridad::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Dos envíos iguales al mismo tiempo (doble clic o dos personas): la BD rechaza el segundo por un índice único.
        // En vez de un error 500, se avisa y se pide recargar.
        $exceptions->render(function (\Illuminate\Database\UniqueConstraintViolationException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Otra persona (u otro clic) acaba de guardar lo mismo. Recarga la página y revisa antes de volver a intentarlo.'], 409);
            }
        });
    })->create();
