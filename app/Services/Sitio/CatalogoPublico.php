<?php

namespace App\Services\Sitio;

use App\Models\Academico\Escuela;
use App\Models\Academico\Programa;
use Illuminate\Support\Str;

/** El panel define qué se publica. Las fichas del afiche solo aportan material editorial. */
class CatalogoPublico
{
    public array $escuelas = [];
    public array $carreras = [];

    public static function actual(): self
    {
        $atributos = request()->attributes;
        if (!$atributos->has(self::class)) {
            $atributos->set(self::class, new self());
        }

        return $atributos->get(self::class);
    }

    private function __construct()
    {
        $plantillas = collect(config('sitio.escuelas'))->keyBy('slug');
        $escuelas = Escuela::with(['programas' => fn ($q) => $q->where('estado', 'activo')->orderBy('nombre')
            ->withExists('modulos')->with(['sedes' => fn ($s) => $s->orderBy('nombre')])])->orderBy('nombre')->get();
        foreach ($escuelas as $modelo) {
            if ($modelo->programas->isEmpty()) {
                continue;
            }
            $slug = $modelo->slug_publico ?? 'escuela-'.$modelo->id;
            $media = $plantillas->get($slug);
            $escuela = [
                'slug' => $slug,
                'nombre' => ($media['corto'] ?? null) === $modelo->nombre
                    ? $media['nombre']
                    : (Str::startsWith(mb_strtolower($modelo->nombre), 'escuela ') ? $modelo->nombre : 'Escuela de '.$modelo->nombre),
                'corto' => $modelo->nombre,
                'icono' => $media['icono'] ?? 'ico-cert',
                'foto' => $media['foto'] ?? 'login',
                'programas' => [],
            ];
            foreach ($modelo->programas as $programa) {
                $p = $this->ficha($programa, $escuela);
                $escuela['programas'][] = [$p['nombre'], $p['slug']];
                $this->carreras[$p['slug']] = $p;
            }
            $this->escuelas[$slug] = $escuela;
        }
    }

    private function ficha(Programa $programa, array $escuela): array
    {
        $slug = $programa->slug_publico ?? 'carrera-'.$programa->id;
        $nombre = Str::after($programa->nombre, 'Técnico Laboral en ');
        $editorial = config("contenido.programas.$slug", []);
        $datos = array_filter([
            $programa->nivel,
            $programa->modalidad,
            $programa->duracion_meses ? $programa->duracion_meses.($programa->duracion_meses == 1 ? ' mes' : ' meses') : null,
            $programa->horas ? $programa->horas.' horas' : null,
        ]);
        $resumen = implode(' · ', $datos);
        $foto = collect([$editorial['foto'] ?? null, ...array_column($editorial['salidas'] ?? [], 4), $editorial['practica'][0] ?? null])
            ->first(fn ($f) => $f && (is_file(public_path('assets/img/'.pathinfo($f, PATHINFO_FILENAME).'.webp')) || is_file(public_path("assets/img/$f"))));

        return [
            'id' => $programa->id,
            'slug' => $slug,
            'nombre' => $nombre,
            'escuela' => $escuela['slug'],
            'icono' => $escuela['icono'],
            'tema_wa' => $nombre,
            'titulo_seo' => $nombre.' · ESAT',
            'descripcion_seo' => $programa->nombre.' · '.$resumen,
            'cierre_titulo' => '¿Listo para formarte en '.$nombre.'?',
            'cierre_texto' => 'Escríbenos para conocer las fechas y los requisitos de inscripción.',
            'foto_portada' => $foto,
            'resumen' => $resumen,
            'sedes' => $programa->sedes->pluck('nombre')->all(),
            'jornadas' => $programa->jornadas ?? [],
            'abierta' => $programa->modulos_exists && $programa->sedes->isNotEmpty(),
            'editorial' => (bool) $editorial,
        ] + $editorial + [
            'lema' => $programa->nivel,
            'intro' => $resumen,
            'competencias' => [],
            'practica' => [null, '', ''],
        ];
    }

    public function recientes(): array
    {
        return collect($this->carreras)->sortByDesc('id')->take(6)->values()->all();
    }
}
