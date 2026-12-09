<?php

namespace App\Http\Controllers\Admin\Docentes;

use App\Services\Academico\DocumentosService;
use App\Http\Requests\Admin\Docentes\RevisionRequest as RevisionDocumentoRequest;
use App\Enums\RolUsuario;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Docentes\DocenteRequest;
use App\Http\Requests\Admin\Docentes\DocumentoRequest;
use App\Models\Academico\DocenteDocumento;
use App\Models\Academico\DocentePerfil;
use App\Models\Academico\Escuela;
use App\Models\Sistema\Auditoria;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class DocenteController extends Controller
{
    private const MESES = ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'];

    public function index(): View
    {
        $docentes = User::where('role', RolUsuario::Docente)
            ->where('sede_id', $this->sedeId())
            ->whereHas('docentePerfil')
            ->with(['docentePerfil.escuela', 'documentosDocente', 'cursosComoDocente' => fn ($q) => $q->where('estado', '!=', 'finalizado')->with(['programa', 'sesiones'])])
            ->orderBy('apellidos')
            ->orderBy('nombres')
            ->get();

        return view('admin.docentes.index', [
            'docentes' => $docentes->map(fn (User $d) => $this->paraVista($d))->values(),
            'escuelas' => Escuela::orderBy('nombre')->get(['id', 'nombre', 'sigla']),
        ]);
    }

    public function store(DocenteRequest $request): JsonResponse
    {
        $datos = $request->validated();

        $docente = DB::transaction(function () use ($datos) {
            $docente = User::create($this->datosUsuario($datos) + [
                'role'     => RolUsuario::Docente,
                'sede_id'  => $this->sedeId(),
                // Convención del proyecto: la clave inicial es el número de documento
                'password' => Hash::make($datos['numero_documento']),
            ]);
            $docente->docentePerfil()->create($this->datosPerfil($datos));

            return $docente;
        });

        Auditoria::registrar('crear', $docente, "Registró al docente {$docente->name} ({$docente->numero_documento}).");

        return response()->json([
            'ok'      => true,
            'mensaje' => "Se registró a {$docente->name}. Usuario y contraseña inicial: {$docente->numero_documento}.",
        ]);
    }

    public function update(DocenteRequest $request, User $docente): JsonResponse
    {
        $this->asegurarDocenteDeSede($docente);
        $datos = $request->validated();

        DB::transaction(function () use ($docente, $datos) {
            $docente->update($this->datosUsuario($datos));
            $docente->docentePerfil()->update($this->datosPerfil($datos));
        });

        Auditoria::registrar('editar', $docente, "Editó los datos del docente {$docente->name}.");

        return response()->json(['ok' => true, 'mensaje' => "Se guardaron los cambios de {$docente->name}."]);
    }

    /** Marca un documento de la contratación: recibido (con su fecha), pendiente o "no aplica" (01-12-2026). */
    public function documento(DocumentoRequest $request, User $docente): JsonResponse
    {
        $this->asegurarDocenteDeSede($docente);
        $nombre = $request->input('documento');
        $estado = $request->input('estado');
        $fila = DocenteDocumento::where('docente_id', $docente->id)->where('documento', $nombre)->first();
        if ($estado === 'pendiente') {
            // Si subió un archivo, la fila se conserva (con su archivo); si no, se borra como antes
            $fila?->archivo_path ? $fila->update(['entregado_en' => null, 'no_aplica' => false]) : $fila?->delete();
        } else {
            $fila = DocenteDocumento::updateOrCreate(['docente_id' => $docente->id, 'documento' => $nombre],
                ['entregado_en' => $estado === 'recibido' ? $request->input('fecha') : null, 'no_aplica' => $estado === 'no_aplica']);
            // Recibido en papel (o "no aplica") mientras había un archivo esperando: ese archivo queda revisado (02-12-2026)
            DocumentosService::cerrarRevision($fila, auth()->user());
        }
        $texto = ['recibido' => 'Recibió', 'pendiente' => 'Marcó como pendiente', 'no_aplica' => 'Marcó que no aplica'][$estado];
        Auditoria::registrar('editar', $docente, "{$texto} «{$nombre}» de {$docente->name}".($estado === 'recibido' ? ' (del '.$request->input('fecha').')' : '').'.');

        return response()->json(['ok' => true, 'documentos' => DocenteDocumento::de($docente->documentosDocente()->get(), today())]);
    }

    /** Aprueba o rechaza (con motivo) el documento que el docente subió escaneado desde su panel (02-12-2026). */
    public function revisarDocumento(RevisionDocumentoRequest $request, User $docente, DocenteDocumento $documento, DocumentosService $documentos): JsonResponse
    {
        $this->asegurarDocenteDeSede($docente);
        abort_unless($documento->docente_id === $docente->id, 404);
        $documentos->revisarDocente($docente, $documento, $request->boolean('aprobar'), $request->input('motivo'), auth()->user());

        return response()->json(['ok' => true, 'documentos' => DocenteDocumento::de($docente->documentosDocente()->get(), today()),
            'mensaje' => $request->boolean('aprobar') ? "Aprobaste «{$documento->documento}»." : "Rechazaste «{$documento->documento}»: le llega el motivo para que suba otro."]);
    }

    public function archivoDocumento(User $docente, DocenteDocumento $documento, DocumentosService $documentos)
    {
        $this->asegurarDocenteDeSede($docente);
        abort_unless($documento->docente_id === $docente->id, 404);

        return $documentos->descargar($documento);
    }

    /** Activo ⇄ inactivo (un docente en proceso pasa a activo). */
    public function cambiarEstado(User $docente): JsonResponse
    {
        $this->asegurarDocenteDeSede($docente);

        $nuevo = $docente->docentePerfil->estado === 'activo' ? 'inactivo' : 'activo';
        if ($nuevo === 'inactivo' && $error = DocenteRequest::gruposACargo($docente)) {
            return response()->json(['ok' => false, 'message' => $error], 422);
        }
        DB::transaction(function () use ($docente, $nuevo) {
            $docente->docentePerfil->update(['estado' => $nuevo]);
            $docente->update(['activo' => $nuevo === 'activo']);
        });

        $verbo = $nuevo === 'activo' ? 'Activó' : 'Desactivó';
        Auditoria::registrar($nuevo === 'activo' ? 'activar' : 'desactivar', $docente, "{$verbo} al docente {$docente->name}.");

        return response()->json([
            'ok'      => true,
            'estado'  => $nuevo,
            'mensaje' => $nuevo === 'activo' ? "La cuenta de {$docente->name} quedó activa." : "La cuenta de {$docente->name} quedó inactiva.",
        ]);
    }

    /* ── Auxiliares ── */

    private function sedeId(): int
    {
        $sedeId = auth()->user()->sedeTrabajoId();
        abort_if(! $sedeId, 403, 'Tu usuario no tiene una sede asignada.');

        return $sedeId;
    }

    /** El admin solo gestiona docentes de su sede. */
    private function asegurarDocenteDeSede(User $docente): void
    {
        abort_unless($docente->isDocente() && $docente->sede_id === $this->sedeId() && $docente->docentePerfil, 404);
    }

    private function datosUsuario(array $d): array
    {
        return [
            'nombres'                 => $d['nombres'],
            'apellidos'               => $d['apellidos'],
            'tipo_documento'          => $d['tipo_documento'],
            'numero_documento'        => $d['numero_documento'],
            'fecha_expedicion'        => $d['fecha_expedicion'] ?? null,
            'departamento_expedicion' => $d['departamento_expedicion'] ?? null,
            'lugar_expedicion'        => $d['lugar_expedicion'] ?? null,
            'email'                   => $d['email'],
            'telefono'                => $d['telefono'],
            'fecha_nacimiento'        => $d['fecha_nacimiento'] ?? null,
            'direccion'               => $d['direccion'] ?? null,
            'departamento_residencia' => $d['departamento_residencia'] ?? null,
            'ciudad_residencia'       => $d['ciudad_residencia'] ?? null,
            'profesion'               => $d['profesion'],
            'titulo_academico'        => $d['titulo_academico'],
            // Solo un docente activo puede ingresar al sistema
            'activo'                  => $d['estado'] === 'activo',
        ];
    }

    private function datosPerfil(array $d): array
    {
        return [
            'escuela_id'  => $d['escuela_id'],
            'vinculacion' => $d['vinculacion'],
            'estado'      => $d['estado'],
        ];
    }

    /** Forma que espera docentes.js. */
    private function paraVista(User $d): array
    {
        $perfil = $d->docentePerfil;
        $fecha  = $d->fecha_nacimiento;
        $tel    = (string) $d->telefono;

        return [
            'id'             => $d->id,
            'nombres'        => $d->nombres,
            'apellidos'      => $d->apellidos,
            'tipo_doc'       => $d->tipo_documento,
            'documento'      => $d->numero_documento,
            'fecha_exp'      => $d->fecha_expedicion?->format('Y-m-d'),
            'depto_exp'      => $d->departamento_expedicion,
            'lugar_exp'      => $d->lugar_expedicion,
            'cedula'         => ctype_digit((string) $d->numero_documento)
                ? number_format((int) $d->numero_documento, 0, ',', '.')
                : $d->numero_documento,
            'email'          => $d->email,
            'telefono_raw'   => $tel,
            'telefono'       => strlen($tel) === 10 ? substr($tel, 0, 3).' '.substr($tel, 3, 3).' '.substr($tel, 6) : $tel,
            'fecha_nac_iso'  => $fecha?->format('Y-m-d'),
            'fecha_nac'      => $fecha ? $fecha->format('d').' '.self::MESES[$fecha->month - 1].' '.$fecha->format('Y') : '—',
            'direccion_raw'  => $d->direccion,
            'depto'          => $d->departamento_residencia,
            'ciudad'         => $d->ciudad_residencia,
            'direccion'      => collect([$d->direccion, $d->ciudad_residencia])->filter()->implode(', ') ?: '—',
            'escuela_id'     => $perfil->escuela_id,
            'escuela'        => $perfil->escuela->nombre,
            'sigla'          => mb_strtolower($perfil->escuela->sigla),
            'titulo'         => $d->profesion,
            'especialidad'   => $d->titulo_academico,
            'vinculacion'    => $perfil->vinculacion,
            'estado'         => $perfil->estado,
            // Documentos de la contratación (01-12-2026): lista, cuántos faltan y cuántos antecedentes vencieron
            'documentos'     => DocenteDocumento::de($d->documentosDocente, today()),
            // Grupos vigentes (no finalizados) que tiene asignados en Grupos
            'programas'      => $d->cursosComoDocente->pluck('programa.nombre')->filter()->unique()->values(),
            'cursos'         => $d->cursosComoDocente->map(fn ($c) => [
                'nombre'   => $c->codigo,
                'programa' => str_replace('Técnico Laboral en ', '', $c->programa?->nombre ?? '—'),
                'grupo'    => "{$c->nombre} — {$c->jornada}",
                'horario'  => $c->sesiones->isEmpty() ? 'Sin horario' : $c->sesiones
                    ->groupBy(fn ($s) => $s->inicio().'–'.$s->fin())
                    ->map(fn ($ses, $rango) => $ses->map(fn ($s) => mb_substr($s->dia, 0, 3))->implode('-').' '.$rango)
                    ->implode(' · '),
            ])->values(),
        ];
    }
}
