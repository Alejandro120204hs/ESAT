<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Los botones de activar, desactivar, finalizar, reabrir u ofrecer alternan el estado: mandan el que vio la pantalla
 * ("desde"). Si otra persona ya lo cambió (dos pestañas, la administración y el Admin a la vez), el clic haría lo contrario de
 * lo que se quiso: por ejemplo "Cerrar sin abrir" reabría el grupo. Entonces se responde 409 y se pide recargar (auditoría
 * general, AG11). Sin "desde" (otra llamada que no sea de las pantallas) se sigue como antes.
 */
final class EstadoEsperado
{
    public static function revisar(Request $request, string $actual): void
    {
        $desde = $request->input('desde');
        if ($desde !== null && (string) $desde !== $actual) {
            abort(response()->json([
                'ok'      => false,
                'message' => 'Otra persona ya lo cambió mientras tenías la página abierta. Recarga la página y vuelve a intentarlo.',
            ], 409));
        }
    }
}
