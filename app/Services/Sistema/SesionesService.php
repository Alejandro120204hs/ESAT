<?php

namespace App\Services\Sistema;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Restablecer la clave de una cuenta desde el panel del Admin. */
class SesionesService
{
    /**
     * La clave vuelve a ser el número de documento (convención del proyecto) y se cierran sus sesiones abiertas:
     * las de la base de datos y la cookie "Recordarme" (cambia el remember_token). Si estaba bloqueada, se desbloquea:
     * es lo que pide quien no puede entrar, y así la secretaría lo resuelve sin esperar al Admin.
     */
    public function restablecerClave(User $u): void
    {
        if ($u->bloqueado_en) {
            app(BloqueoService::class)->desbloquear($u);
        }
        $u->forceFill(['password' => Hash::make((string) $u->numero_documento), 'remember_token' => Str::random(60)])->save();
        $this->cerrarSesiones($u);
    }

    /**
     * Cierra las sesiones abiertas de la cuenta (las de la base de datos), salvo $salvo (la de quien la está usando). La usan
     * restablecer la clave, cambiarla en el perfil y recuperarla por correo: quien tenía una sesión ajena abierta la pierde
     * (auditoría general).
     */
    public function cerrarSesiones(User $u, ?string $salvo = null): void
    {
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $u->id)
                ->when($salvo, fn ($q) => $q->where('id', '!=', $salvo))->delete();
        }
    }
}
