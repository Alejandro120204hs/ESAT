<?php

namespace App\Support;

use App\Models\Academico\Escuela;
use App\Models\Academico\Programa;
use Illuminate\Support\Str;

/**
 * El catálogo del afiche "Carreras técnicas" (16-11-2026; config/sitio.php: 8 escuelas y 41 carreras) cargado en la plataforma
 * (decidido con el usuario el 03-12-2026), para que el sitio público y Escuelas y carreras usen los mismos nombres y la
 * inscripción en línea encuentre cada carrera. Cada carrera que no existe entra "En aprobación" y sin los datos que el afiche
 * no trae (precio, duración, jornadas, cupo y malla: quedan en 0 / vacíos y las pantallas dicen "Por completar"); el Admin
 * los completa en Escuelas y carreras y la activa. Una carrera que ya existe con el mismo nombre no se toca. Se puede correr
 * otra vez sin duplicar nada (lo usa DatabaseSeeder en una instalación nueva).
 */
class CatalogoAfiche
{
    public const PREFIJO = 'Técnico Laboral en ';

    /** @return array{escuelas: int, carreras: int} cuántas se crearon */
    public static function cargar(): array
    {
        $creadas = ['escuelas' => 0, 'carreras' => 0];
        $existentes = Programa::pluck('nombre')->map(fn ($n) => self::clave($n))->all();
        $vinculados = Programa::whereNotNull('slug_publico')->pluck('slug_publico')->flip();

        foreach (config('sitio.escuelas') as $e) {
            $escuela = Escuela::where('slug_publico', $e['slug'])->first() ?? Escuela::where('nombre', $e['corto'])->first();
            if (! $escuela) {
                $escuela = Escuela::create(['nombre' => $e['corto'], 'sigla' => Escuela::siglaLibre($e['corto'])]);
                $escuela->forceFill(['slug_publico' => $e['slug']])->save();
                $creadas['escuelas']++;
            }
            foreach ($e['programas'] as [$nombre, $slug]) {
                if ($vinculados->has($slug) || in_array(self::clave($nombre), $existentes, true)) {
                    continue;
                }
                $programa = Programa::create([
                    'escuela_id' => $escuela->id, 'codigo' => self::codigo($escuela), 'nombre' => self::PREFIJO.$nombre,
                    'nivel' => 'Técnico Laboral', 'modalidad' => 'Presencial', 'horas' => 0, 'jornadas' => [], 'cupo_grupo' => 0,
                    'precio_total' => 0, 'matricula' => 0, 'duracion_meses' => 0, 'tipo_periodo' => 'semestre', 'duracion_periodos' => 0,
                    'estado' => 'en_aprobacion',
                ]);
                $programa->forceFill(['slug_publico' => $slug])->save();
                $existentes[] = self::clave($nombre);
                $creadas['carreras']++;
            }
        }

        return $creadas;
    }

    /** El nombre sin "Técnico Laboral en", sin tildes ni signos: así se reconoce la misma carrera en el sitio y en la plataforma. */
    public static function clave(string $nombre): string
    {
        return Str::slug(Str::startsWith($nombre, self::PREFIJO) ? Str::after($nombre, self::PREFIJO) : $nombre);
    }

    private static function codigo(Escuela $escuela): string
    {
        for ($n = 1; ; $n++) {
            $codigo = sprintf('ESA-%s-%03d', $escuela->sigla, $n);
            if (! Programa::where('codigo', $codigo)->exists()) {
                return $codigo;
            }
        }
    }
}
