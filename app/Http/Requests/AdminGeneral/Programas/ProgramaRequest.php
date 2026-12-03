<?php

namespace App\Http\Requests\AdminGeneral\Programas;

use App\Http\Requests\Admin\Programas\ProgramaRequest as ProgramaSedeRequest;
use App\Models\Academico\Programa;
use App\Models\Finanzas\Matricula;
use App\Models\Institucional\Sede;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use App\Services\Academico\CalificacionService;

/**
 * Programa del catálogo (Admin): las mismas reglas de la secretaría —no puede invalidar sus grupos vigentes
 * (cupo, jornadas, horas, cruces de docente)— más la malla de módulos. Las horas del programa son la suma de
 * los módulos, y la malla no se cambia cuando sus módulos ya tienen notas o contenido del Aula virtual.
 */
class ProgramaRequest extends ProgramaSedeRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $modulos = collect((array) $this->input('modulos', []))->map(fn ($m) => [
            'nombre' => preg_replace('/\s+/u', ' ', trim((string) ($m['nombre'] ?? ''))),
            'horas'  => is_numeric($m['horas'] ?? null) ? (int) $m['horas'] : null,
        ])->values();
        $this->merge([
            'nombre'     => preg_replace('/\s+/u', ' ', trim((string) $this->input('nombre'))),
            'resolucion' => trim((string) $this->input('resolucion')),
            'modulos'    => $modulos->all(),
            'horas'      => $modulos->sum('horas'),
        ]);
        // Sedes donde se ofrece (paso 4); si no llegan, al crear no se ofrece en ninguna y al editar no cambian
        if ($this->has('sedes')) {
            $this->merge(['sedes' => array_values(array_unique(array_map('intval', (array) $this->input('sedes'))))]);
        }
    }

    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'nombre'           => array_merge(['min:10'], parent::rules()['nombre']),
            'codigo'           => ['required', 'string', 'regex:/^[A-Z0-9-]{4,20}$/', ...array_slice(parent::rules()['codigo'], 2)],
            'resolucion'       => ['required', 'string', 'min:5', 'max:255'],
            'cupo_grupo'       => ['required', 'integer', 'min:5', 'max:60'],
            'duracion_meses'   => ['required', 'integer', 'min:3', 'max:36'],
            'precio_total'     => ['required', 'integer', 'min:100000', 'max:999999999', 'multiple_of:100'],
            'matricula'        => ['required', 'integer', 'min:0', 'multiple_of:100', 'lte:precio_total'],
            'modulos'          => ['required', 'array', 'min:1', 'max:30'],
            'modulos.*.nombre' => ['required', 'string', 'min:3', 'max:100'],
            'modulos.*.horas'  => ['required', 'integer', 'min:8', 'max:2000'],
            'sedes'            => ['sometimes', 'array'],
            'sedes.*'          => ['integer', Rule::exists('sedes', 'id')],
        ]);
    }

    public function after(): array
    {
        return array_merge(parent::after(), [fn (Validator $v) => $this->validarSedes($v), function (Validator $v) {
            $programa = $this->route('programa');
            if (! $programa || $v->errors()->isNotEmpty()) {
                return;
            }
            // Sacarlo de "activo" desde el formulario (en aprobación o inactivo) tiene la regla del botón Desactivar: con grupos
            // vigentes o aplazados dejaría de recibir matrículas en grupos que están en clases
            if ($programa->estado === 'activo' && $this->input('estado') !== 'activo' && $error = $programa->impedimentoParaRetirar()) {
                $v->errors()->add('estado', "No puede dejar de estar activo: en las sedes {$error}");
            }
            // Las cuotas, el fin del grupo y el grado de quien está matriculado salen de la duración
            $cambiaDuracion = $this->integer('duracion_meses') !== (int) $programa->duracion_meses
                || $this->input('tipo_periodo') !== $programa->tipo_periodo;
            if ($cambiaDuracion && ($n = self::vigentes($programa))) {
                $v->errors()->add('duracion_meses', "Tiene {$n} ".($n === 1 ? 'estudiante con matrícula vigente' : 'estudiantes con matrícula vigente')
                    .': la duración no se cambia hasta que terminen, porque sus cuotas y su grado dependen de ella.');
            }
            $antes = $programa->modulos->map(fn ($m) => [$m->nombre, (int) $m->horas])->all();
            $ahora = collect($this->input('modulos'))->map(fn ($m) => [$m['nombre'], (int) $m['horas']])->all();
            if ($antes === $ahora) {
                return;
            }
            if (Programa::mallaEnUso([$programa->id])) {
                $v->errors()->add('modulos', 'La malla ya no se puede cambiar: sus módulos ya tienen notas o contenido del Aula virtual (evaluaciones, actividades o material).');

                return;
            }
            // Un módulo que ya empezó en algún grupo no se cambia, no se quita ni se mueve: sus clases ya se dictaron con él (DC1).
            // Los que todavía no empiezan en ningún grupo sí, y se pueden agregar módulos al final (auditoría general, AG18)
            if ($empezado = self::moduloEmpezado($programa, $antes, $ahora)) {
                $v->errors()->add('modulos', "El módulo «{$empezado}» ya empezó en un grupo: no se cambia, no se quita ni se mueve. "
                    .'Solo se pueden cambiar los módulos que todavía no empiezan en ningún grupo, o agregar otros al final.');
            }
        }]);
    }

    /** El nombre del primer módulo ya empezado en algún grupo vigente que la malla nueva cambia, quita o mueve (null si ninguno). */
    private static function moduloEmpezado(Programa $programa, array $antes, array $ahora): ?string
    {
        $hoy = today()->toDateString();
        $empezados = [];
        foreach ($programa->cursos()->where('estado', '!=', 'finalizado')->get() as $c) {
            foreach (app(CalificacionService::class)->fechasModulos($c) as $m) {
                if ($m['ini'] <= $hoy) {
                    $empezados[$m['id']] = true;
                }
            }
        }
        foreach ($programa->modulos->values() as $i => $mod) {
            if (isset($empezados[$mod->id]) && ($ahora[$i] ?? null) !== $antes[$i]) {
                return $mod->nombre;
            }
        }

        return null;
    }

    public function attributes(): array
    {
        return parent::attributes() + [
            'modulos' => 'malla', 'modulos.*.nombre' => 'nombre del módulo', 'modulos.*.horas' => 'horas del módulo', 'sedes' => 'sedes',
        ];
    }

    public function messages(): array
    {
        return parent::messages() + [
            'codigo.regex'          => 'El código lleva solo letras, números y guiones (de 4 a 20).',
            'sedes.*.exists'        => 'Una de las sedes ya no existe.',
            'precio_total.multiple_of' => 'Usa un valor redondo (múltiplo de $ 100).',
            'matricula.multiple_of' => 'Usa un valor redondo (múltiplo de $ 100).',
            'modulos.required'      => 'Agrega al menos un módulo.',
            'modulos.min'           => 'Agrega al menos un módulo.',
        ];
    }

    /**
     * Las mismas reglas del interruptor de la ficha (ProgramaController::oferta): no se quita de una sede con grupos
     * vigentes, y un programa inactivo no se ofrece en sedes nuevas.
     */
    private function validarSedes(Validator $v): void
    {
        if (! $this->has('sedes') || $v->errors()->hasAny(['sedes', 'sedes.*'])) {
            return;
        }
        $programa = $this->route('programa');
        $nuevas = $this->input('sedes');
        $actuales = $programa ? $programa->sedes()->pluck('sedes.id')->all() : [];

        foreach (Sede::whereIn('id', array_diff($actuales, $nuevas))->orderBy('nombre')->get() as $sede) {
            if ($error = $programa->impedimentoParaRetirar($sede->id)) {
                $v->errors()->add('sedes', "No se puede quitar de {$sede->nombre}: {$error}");

                return;
            }
        }
        $estado = $programa?->estado === 'inactivo' ? 'inactivo' : $this->input('estado');
        if ($estado === 'inactivo' && array_diff($nuevas, $actuales)) {
            $v->errors()->add('sedes', 'La carrera está inactiva: actívala antes de ofrecerla en más sedes.');
        }
    }

    /** Estudiantes con matrícula activa o aplazada en el programa. */
    public static function vigentes(Programa $programa): int
    {
        return Matricula::where('programa_id', $programa->id)->whereIn('estado', Matricula::VIGENTES)->count();
    }
}
