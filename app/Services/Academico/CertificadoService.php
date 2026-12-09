<?php

namespace App\Services\Academico;

use App\Models\Academico\Certificado;
use App\Models\Finanzas\Matricula;
use App\Models\Institucional\Configuracion;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use App\Support\Archivos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Certificados de grado (decidido con el usuario el 03-12-2026): la administración de la sede (o el Admin, con "Entrar a la
 * sede") sube el diploma firmado y escaneado de una carrera terminada (matrícula graduada): PDF, JPG o PNG de hasta 5 MB,
 * disco privado certificados/{sede}. La primera vez recibe número (CG-AAAA-NNNNN, consecutivo que nunca retrocede);
 * reemplazar el archivo lo conserva. El estudiante lo descarga desde su panel (Mis certificados). La página pública para
 * comprobarlo con un código se quitó el mismo día (lo pidió el usuario).
 */
class CertificadoService
{
    public const DISCO = 'local';
    public const EXTENSIONES = ['pdf', 'jpg', 'jpeg', 'png'];
    public const MAX_KB = 5120;

    public function subir(Matricula $matricula, UploadedFile $archivo, User $quien): Certificado
    {
        $ruta = $archivo->store("certificados/{$matricula->sede_id}", self::DISCO);
        $viejo = null;
        try {
            $cert = DB::transaction(function () use ($matricula, $archivo, $quien, $ruta, &$viejo) {
                $m = Matricula::whereKey($matricula->id)->lockForUpdate()->with('estudiante', 'programa')->firstOrFail();
                if ($m->estado !== 'graduado') {
                    throw ValidationException::withMessages(['archivo' => 'Solo se sube el diploma de una carrera terminada: primero se gradúa la matrícula.']);
                }
                $datos = ['archivo_path' => $ruta, 'archivo_nombre' => Archivos::nombre($archivo), 'archivo_tamano' => $archivo->getSize(), 'subido_por' => $quien->id];
                $c = Certificado::where('matricula_id', $m->id)->lockForUpdate()->first();
                if ($c) {
                    $viejo = $c->archivo_path;
                    $c->update($datos);
                    Auditoria::registrar('editar', $m, "Reemplazó el diploma de grado {$c->numero} de {$m->estudiante->name} ({$m->programa->nombre}).", $m->sede_id);

                    return $c;
                }
                $c = Certificado::create($datos + ['matricula_id' => $m->id, 'numero' => $this->siguienteNumero(),
                    'fecha_grado' => $m->estado_fecha ?? today()]);
                Auditoria::registrar('crear', $m, "Subió el diploma de grado {$c->numero} de {$m->estudiante->name} ({$m->programa->nombre}).", $m->sede_id);

                return $c;
            });
        } catch (\Throwable $e) {
            Storage::disk(self::DISCO)->delete($ruta);
            throw $e;
        }
        DB::afterRollBack(fn () => Storage::disk(self::DISCO)->delete($ruta));
        if ($viejo) {
            DB::afterCommit(fn () => Storage::disk(self::DISCO)->delete($viejo));
        }

        return $cert;
    }

    public function descargar(Certificado $c): StreamedResponse
    {
        abort_unless(Storage::disk(self::DISCO)->exists($c->archivo_path), 404);

        return Storage::disk(self::DISCO)->download($c->archivo_path, $c->archivo_nombre);
    }

    private function siguienteNumero(): string
    {
        $anio = now()->year;
        $fila = Configuracion::bloquear("ultimo_certificado_{$anio}");
        $n = (int) $fila->valor + 1;
        $fila->update(['valor' => (string) $n]);

        return sprintf('CG-%d-%05d', $anio, $n);
    }
}
