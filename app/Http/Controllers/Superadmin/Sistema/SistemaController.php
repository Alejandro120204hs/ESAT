<?php

namespace App\Http\Controllers\Superadmin\Sistema;

use App\Http\Controllers\Controller;
use App\Models\Sistema\Auditoria;
use App\Services\Sistema\EstadoSistemaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Panel Superadmin › Estado del sistema (02-12-2026, decidido con el usuario): el inicio del creador del sistema. Muestra
 * si el correo, la tarea diaria, los errores, el espacio y la configuración de producción están bien, manda un correo de
 * prueba y prende o apaga el modo mantenimiento. No maneja nada de ESAT: eso es del Admin.
 */
class SistemaController extends Controller
{
    public function __construct(private EstadoSistemaService $estado) {}

    public function index(): View
    {
        return view('superadmin.dashboard', ['datos' => $this->estado->datos()]);
    }

    /** Envía un correo de prueba a la cuenta del Superadmin con la configuración de hoy. */
    public function correoPrueba(): JsonResponse
    {
        $u = auth()->user();
        try {
            Mail::raw("Este es un correo de prueba de la plataforma de ESAT.\n\nSi lo recibes, el correo está bien configurado: "
                ."los mensajes de \"¿Olvidaste tu contraseña?\" sí van a llegar.\n\nEnviado el ".now()->format('d/m/Y H:i').'.',
                fn ($m) => $m->to($u->email)->subject('Correo de prueba de la plataforma ESAT'));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'message' => 'No se pudo enviar: '.Str::limit($e->getMessage(), 250)], 422);
        }
        Auditoria::registrar('editar', $u, "Envió un correo de prueba a {$u->email}.");
        $real = ! in_array(config('mail.default'), ['log', 'array'], true);

        return response()->json(['ok' => true, 'mensaje' => $real
            ? "Se envió a {$u->email}. Revisa la bandeja de entrada (y la de spam)."
            : 'El correo está sin configurar: el mensaje quedó en el registro del servidor y no llegó a ningún buzón.']);
    }

    /**
     * Prende o apaga el modo mantenimiento. Al prenderlo, todos ven la página de mantenimiento (errors.503) salvo
     * quien tenga el pase: el Superadmin lo recibe en el mismo paso (`bypass`) para seguir trabajando.
     */
    public function mantenimiento(Request $request): JsonResponse
    {
        $request->validate(['activo' => ['required', 'boolean']]);
        $u = auth()->user();
        if ($request->boolean('activo')) {
            $secreto = Str::random(32);
            // Sin --render: la página 503 se arma en cada visita con la sesión de quien entra (con --render quedaba armada
            // con la del Superadmin y le mostraba a todos el botón "Ir a mi panel" hacia /superadmin)
            // Si no se pudo (por ejemplo, storage sin permiso de escritura) se dice: antes el panel decía "prendido" y el sitio
            // seguía atendiendo (auditoría general)
            if (Artisan::call('down', ['--secret' => $secreto, '--retry' => 60]) !== 0 || ! app()->maintenanceMode()->active()) {
                return response()->json(['ok' => false, 'message' => 'No se pudo prender el modo mantenimiento: revisa que la carpeta storage/framework se pueda escribir.'], 422);
            }
            Auditoria::registrar('desactivar', $u, 'Prendió el modo mantenimiento: la plataforma no atiende a nadie más.');

            return response()->json(['ok' => true, 'bypass' => '/'.$secreto,
                'mensaje' => 'Modo mantenimiento prendido: solo tú puedes entrar. Apágalo cuando termines.']);
        }
        if (Artisan::call('up') !== 0 || app()->maintenanceMode()->active()) {
            return response()->json(['ok' => false, 'message' => 'No se pudo apagar el modo mantenimiento. Por SSH, en la carpeta de la plataforma: php artisan up'], 422);
        }
        Auditoria::registrar('activar', $u, 'Apagó el modo mantenimiento: la plataforma vuelve a atender a todos.');

        return response()->json(['ok' => true, 'mensaje' => 'Modo mantenimiento apagado: la plataforma volvió a atender a todos.']);
    }
}
