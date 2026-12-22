<?php

namespace App\Http\Controllers\Sitio;

use App\Http\Controllers\Controller;
use App\Services\Sitio\CatalogoPublico;
use Illuminate\Contracts\View\View;

class PaginaController extends Controller
{
    public function programa(string $slug): View
    {
        $catalogo = CatalogoPublico::actual();
        $programa = $catalogo->carreras[$slug] ?? abort(404);
        $escuela = $catalogo->escuelas[$programa['escuela']];
        $hermanos = collect($escuela['programas'])->reject(fn ($p) => $p[1] === $slug)
            ->map(fn ($p) => $catalogo->carreras[$p[1]])->values()->all();

        return view('paginas.programa', compact('slug', 'programa', 'escuela', 'hermanos'));
    }

    public function escuela(string $slug): View
    {
        $catalogo = CatalogoPublico::actual();
        $escuela = $catalogo->escuelas[$slug] ?? abort(404);
        $programas = collect($escuela['programas'])->map(fn ($p) => $catalogo->carreras[$p[1]])->all();

        return view('paginas.escuela', compact('escuela', 'programas'));
    }
}
