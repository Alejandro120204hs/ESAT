<?php

namespace App\Services\Academico;

use App\Models\Academico\DocenteDocumento;
use App\Models\Academico\EstudianteDocumento;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Support\Archivos;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Documentos escaneados (decidido con el usuario el 02-12-2026): el estudiante y el docente suben sus documentos desde su
 * panel (PDF, JPG o PNG de hasta 5 MB) y quedan "en revisión"; la administración de la sede (o el Admin) los aprueba o los
 * rechaza con motivo, y quien lo subió manda otro. También se pueden seguir entregando en papel (sin archivo).
 * Subir un archivo nuevo borra la revisión anterior (revisado_en = null): así se sabe qué falta por revisar.
 * Los archivos van al disco privado: documentos/estudiantes/{id} y documentos/docentes/{id}.
 */
class DocumentosService
{
    public const DISCO = 'local';
    public const EXTENSIONES = ['pdf', 'jpg', 'jpeg', 'png'];
    public const MAX_KB = 5120;

    /** El estudiante sube (o cambia) un documento que todavía no está aprobado. */
    public function subirEstudiante(User $estudiante, EstudianteDocumento $doc, UploadedFile $archivo): void
    {
        $this->guardar($archivo, "documentos/estudiantes/{$estudiante->id}", function (array $datos) use ($estudiante, $doc) {
            $d = EstudianteDocumento::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            if ($d->entregado_en) {
                throw ValidationException::withMessages(['archivo' => 'Este documento ya está aprobado. Si hay un error, pídelo en la administración de tu sede.']);
            }
            $viejo = $d->archivo_path;
            $d->update($datos + ['revisado_en' => null, 'revisado_por' => null, 'motivo_rechazo' => null]);
            Auditoria::registrar('editar', $estudiante, "{$estudiante->name} subió «{$d->documento}» para revisión.", $estudiante->sede_id);

            return $viejo;
        });
    }

    /**
     * El docente sube un documento de su lista: uno pendiente, rechazado, vencido o en revisión (uno recibido y vigente no se
     * cambia). $fecha = la que dice el documento (los antecedentes vencen al año de esa fecha).
     */
    public function subirDocente(User $docente, string $nombre, ?string $fecha, UploadedFile $archivo): void
    {
        $this->guardar($archivo, "documentos/docentes/{$docente->id}", function (array $datos) use ($docente, $nombre, $fecha) {
            User::whereKey($docente->id)->lockForUpdate()->first();
            $d = DocenteDocumento::where('docente_id', $docente->id)->where('documento', $nombre)->lockForUpdate()->first();
            $estado = collect(DocenteDocumento::de(collect($d ? [$d] : []), today())['lista'])->firstWhere('nombre', $nombre)['estado'];
            if (in_array($estado, ['recibido', 'no_aplica'], true)) {
                throw ValidationException::withMessages(['archivo' => $estado === 'recibido'
                    ? 'Este documento ya está recibido y vigente. Si hay un error, pídelo en la administración de tu sede.'
                    : 'La administración marcó que este documento no aplica para ti.']);
            }
            $viejo = $d?->archivo_path;
            $datos += ['fecha_documento' => $fecha ?: today()->toDateString(), 'revisado_en' => null, 'revisado_por' => null, 'motivo_rechazo' => null];
            $d ? $d->update($datos) : DocenteDocumento::create($datos + ['docente_id' => $docente->id, 'documento' => $nombre]);
            Auditoria::registrar('editar', $docente, "{$docente->name} subió «{$nombre}» para revisión.", $docente->sede_id);

            return $viejo;
        });
    }

    /** Aprueba o rechaza (con motivo) el archivo que subió el estudiante. */
    public function revisarEstudiante(User $estudiante, EstudianteDocumento $doc, bool $aprobar, ?string $motivo, User $revisor): EstudianteDocumento
    {
        return DB::transaction(function () use ($estudiante, $doc, $aprobar, $motivo, $revisor) {
            $d = EstudianteDocumento::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            $this->asegurarPorRevisar($d);
            $d->update(['revisado_en' => now(), 'revisado_por' => $revisor->id, 'motivo_rechazo' => $aprobar ? null : $motivo,
                'entregado_en' => $aprobar ? now() : null]);
            Auditoria::registrar('editar', $estudiante, ($aprobar ? 'Aprobó' : 'Rechazó')." «{$d->documento}» que subió {$estudiante->name}"
                .($aprobar ? '.' : ": {$motivo}"));

            return $d;
        });
    }

    /** Aprueba (queda recibido con la fecha del documento) o rechaza el archivo que subió el docente. */
    public function revisarDocente(User $docente, DocenteDocumento $doc, bool $aprobar, ?string $motivo, User $revisor): void
    {
        DB::transaction(function () use ($docente, $doc, $aprobar, $motivo, $revisor) {
            $d = DocenteDocumento::whereKey($doc->id)->lockForUpdate()->firstOrFail();
            $this->asegurarPorRevisar($d);
            $d->update(['revisado_en' => now(), 'revisado_por' => $revisor->id, 'motivo_rechazo' => $aprobar ? null : $motivo]
                + ($aprobar ? ['entregado_en' => $d->fecha_documento ?? today(), 'no_aplica' => false] : []));
            Auditoria::registrar('editar', $docente, ($aprobar ? 'Aprobó' : 'Rechazó')." «{$d->documento}» que subió {$docente->name}"
                .($aprobar ? ' (del '.($d->fecha_documento ?? today())->toDateString().').' : ": {$motivo}"));
        });
    }

    /**
     * Al marcar un documento como recibido en papel (o "no aplica") mientras hay un archivo esperando, ese archivo queda
     * revisado: ya no aparece como pendiente de revisión.
     */
    public static function cerrarRevision(Model $d, User $revisor): void
    {
        if (EstudianteDocumento::porRevisar($d)) {
            $d->update(['revisado_en' => now(), 'revisado_por' => $revisor->id, 'motivo_rechazo' => null]);
        }
    }

    public function descargar(Model $d): StreamedResponse
    {
        abort_unless($d->archivo_path && Storage::disk(self::DISCO)->exists($d->archivo_path), 404);

        return Storage::disk(self::DISCO)->download($d->archivo_path, $d->archivo_nombre ?: 'documento');
    }

    /**
     * Guarda el archivo antes de la transacción y la abre; $escribir devuelve la ruta vieja. El archivo nuevo se borra si algo
     * falla (también si la petición se deshace después) y el viejo solo cuando la petición confirma (como el Aula, ES13).
     */
    private function guardar(UploadedFile $archivo, string $carpeta, callable $escribir): void
    {
        $ruta = $archivo->store($carpeta, self::DISCO);
        $datos = ['archivo_path' => $ruta, 'archivo_nombre' => Archivos::nombre($archivo), 'archivo_tamano' => $archivo->getSize(), 'subido_en' => now()];
        try {
            $viejo = DB::transaction(fn () => $escribir($datos));
        } catch (\Throwable $e) {
            Storage::disk(self::DISCO)->delete($ruta);
            throw $e;
        }
        DB::afterRollBack(fn () => Storage::disk(self::DISCO)->delete($ruta));
        if ($viejo && $viejo !== $ruta) {
            DB::afterCommit(fn () => Storage::disk(self::DISCO)->delete($viejo));
        }
    }

    private function asegurarPorRevisar(Model $d): void
    {
        if (! EstudianteDocumento::porRevisar($d)) {
            throw ValidationException::withMessages(['revision' => 'Ese documento ya no está esperando revisión. Recarga la página.']);
        }
    }
}
