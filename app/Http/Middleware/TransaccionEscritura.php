<?php

namespace App\Http\Middleware;

use App\Models\Academico\Curso;
use App\Models\Institucional\Configuracion;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Cada petición que escribe (paneles de la secretaría, del Admin y del docente) es una sola transacción: el cambio y su
 * línea en la auditoría quedan juntos o no queda ninguno. Laravel convierte las excepciones del controlador en respuesta
 * antes de volver aquí, así que se confirma solo si la respuesta salió bien (2xx/3xx); un 4xx o 5xx deshace todo.
 */
class TransaccionEscritura
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        DB::beginTransaction();
        try {
            // Debe ocurrir antes de los Form Requests que consultan cruces y estudiantes.
            if ($request->routeIs('admin.horarios.update', 'admin.cursos.*')) {
                Configuracion::bloquear('agenda_sede_'.$request->user()->sedeTrabajoId());
                if (($curso = $request->route('curso')) instanceof Curso) {
                    $request->route()->setParameter('curso', Curso::whereKey($curso->id)->lockForUpdate()->firstOrFail());
                }
            }
            $version = match (true) {
                $request->routeIs('docente.asistencia.*') => 'version_asistencia',
                $request->routeIs('docente.notas.*') => 'version_notas',
                default => null,
            };
            if ($version) {
                $curso = $request->route('curso');
                $grupo = Curso::whereKey($curso instanceof Curso ? $curso->id : $curso)->lockForUpdate()->first();
                if ($grupo && $request->has('version') && (string) $request->input('version') !== (string) $grupo->$version) {
                    abort(409, 'Otra persona actualizó este grupo. Conserva tus cambios y recarga antes de volver a guardar.');
                }
            }
            $respuesta = $next($request);
            if ($version && $grupo && $respuesta->isSuccessful()) {
                DB::table('cursos')->where('id', $grupo->id)->increment($version);
                $respuesta->headers->set('X-Version-Grupo', (string) ($grupo->$version + 1));
            }
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $respuesta->isSuccessful() || $respuesta->isRedirection() ? DB::commit() : DB::rollBack();

        return $respuesta;
    }
}
