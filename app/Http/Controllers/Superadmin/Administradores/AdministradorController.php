<?php

namespace App\Http\Controllers\Superadmin\Administradores;

use App\Enums\RolUsuario;
use App\Http\Controllers\Controller;
use App\Http\Requests\Superadmin\Administradores\AdminRequest;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Services\Sistema\SesionesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;
use App\Support\EstadoEsperado;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Panel Superadmin › Admin de ESAT: el Superadmin crea y maneja las cuentas del Admin (rol admin_general, sin sede). Puede
 * haber más de una (02-12-2026, lo pidió el usuario: si cambia la persona o ESAT quiere dos); siempre queda al menos una activa. Las secretarías de cada sede las crea el Admin desde su panel (Estructura › Secretarías), no el Superadmin.
 */
class AdministradorController extends Controller
{
    public function index(): View
    {
        return view('superadmin.administradores', [
            'admins' => User::where('role', RolUsuario::AdminGeneral)->orderByDesc('activo')->orderBy('id')->get(),
            'tipos'  => AdminRequest::TIPOS_DOCUMENTO,
        ]);
    }

    /** Crea una cuenta de Admin de ESAT (puede haber varias). La clave inicial es su número de documento. */
    public function store(AdminRequest $request): JsonResponse
    {
        $admin = User::create($request->datos() + [
            'role'     => RolUsuario::AdminGeneral,
            'sede_id'  => null,
            'password' => Hash::make($request->validated('numero_documento')),
            'activo'   => true,
        ]);
        Auditoria::registrar('crear', $admin, "Creó la cuenta del Admin de ESAT de {$admin->name}.");

        return response()->json(['ok' => true, 'mensaje' => "Se creó la cuenta de {$admin->name}. Su clave inicial es su número de documento."]);
    }

    public function update(AdminRequest $request, User $administrador): JsonResponse
    {
        $this->asegurarAdmin($administrador);
        $administrador->fill($request->datos());
        if (! $administrador->isDirty()) {
            return response()->json(['ok' => true, 'mensaje' => 'No había cambios que guardar.']);
        }
        $administrador->save();
        Auditoria::registrar('editar', $administrador, "Editó la cuenta del Admin de ESAT de {$administrador->name}.");

        return response()->json(['ok' => true, 'mensaje' => "Se guardaron los cambios de {$administrador->name}."]);
    }

    /** Activa o desactiva la cuenta. Desactivada pierde la sesión en su siguiente petición (EnsureAccountIsEnabled). */
    public function toggleActivo(Request $request, User $administrador): JsonResponse
    {
        $this->asegurarAdmin($administrador);
        EstadoEsperado::revisar($request, $administrador->activo ? 'activo' : 'inactivo');   // AG11
        // ESAT nunca se queda sin quien la maneje: el último Admin activo no se desactiva (primero se crea o activa otro). Con
        // las cuentas del Admin bloqueadas: dos desactivaciones a la vez no dejan cero (auditoría general)
        $sinOtro = DB::transaction(function () use ($administrador) {
            $activos = User::where('role', RolUsuario::AdminGeneral)->where('activo', true)->lockForUpdate()->pluck('id');
            $administrador->refresh();
            if ($administrador->activo && $activos->reject(fn ($id) => $id === $administrador->id)->isEmpty()) {
                return true;
            }
            $administrador->update(['activo' => ! $administrador->activo]);

            return false;
        });
        if ($sinOtro) {
            return response()->json(['ok' => false, 'message' => "{$administrador->name} es el único Admin activo: crea o activa otro antes de desactivarlo, "
                .'para que ESAT no se quede sin quien la maneje.'], 422);
        }
        Auditoria::registrar($administrador->activo ? 'activar' : 'desactivar', $administrador,
            ($administrador->activo ? 'Activó' : 'Desactivó')." la cuenta del Admin de ESAT de {$administrador->name}.");

        return response()->json([
            'ok'      => true,
            'activo'  => $administrador->activo,
            'mensaje' => $administrador->activo ? "La cuenta de {$administrador->name} quedó activa." : "La cuenta de {$administrador->name} quedó inactiva: ya no puede ingresar.",
        ]);
    }

    /** La clave vuelve a ser su número de documento y se cierran sus sesiones abiertas (también "Recordarme"). */
    public function restablecerClave(User $administrador, SesionesService $sesiones): JsonResponse
    {
        $this->asegurarAdmin($administrador);
        $sesiones->restablecerClave($administrador);
        Auditoria::registrar('editar', $administrador, "Restableció la clave del Admin de ESAT {$administrador->name}.");

        return response()->json(['ok' => true, 'mensaje' => "La clave de {$administrador->name} volvió a ser su número de documento."]);
    }

    /** Estas rutas reciben cualquier id de users: solo tocan la cuenta del Admin de ESAT (HALLAZGOS C4). */
    private function asegurarAdmin(User $usuario): void
    {
        abort_unless($usuario->isAdminGeneral(), 404);
    }
}
