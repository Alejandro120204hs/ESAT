<?php

namespace Tests\Feature\Sitio;

use App\Models\Academico\Programa;
use App\Support\CatalogoAfiche;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Admin\DatosAcademicos;
use Tests\TestCase;

class CatalogoPublicoTest extends TestCase
{
    use DatosAcademicos, RefreshDatabase;

    public function test_publicar_editar_y_retirar_sin_cambiar_archivos(): void
    {
        $this->prepararSede();
        $this->escuela->update(['nombre' => 'Diseño Digital']);
        $p = $this->programa(['Noche'], 800, 8);
        $p->update(['nombre' => 'Técnico Laboral en Diseño de Interfaces', 'estado' => 'en_aprobacion']);
        $url = '/carreras/carrera-'.$p->id;
        $escuela = '/escuelas/escuela-'.$this->escuela->id;
        $this->get('/')->assertOk()->assertDontSee('Diseño de Interfaces')->assertDontSee('Diseño Digital');
        $this->get($url)->assertNotFound();
        $this->get($escuela)->assertNotFound();

        $p->update(['estado' => 'activo']);
        $this->get('/')->assertOk()->assertSee('Diseño de Interfaces')->assertSee(url($url))->assertSee(url($escuela));
        $this->get($escuela)->assertOk()->assertSee('Diseño de Interfaces');
        $this->get($url)->assertOk()->assertSee('8 meses')->assertSee('800 horas')->assertSee('Noche')
            ->assertSee($this->sede->nombre)->assertSee('inscripcion?carrera=carrera-'.$p->id);
        $this->get('/inscripcion?carrera=carrera-'.$p->id)->assertOk()->assertViewHas('datos', fn ($datos) => $datos['carrera'] === $p->id);
        $p->update(['nombre' => 'Interfaces Digitales']);
        $this->get($url)->assertOk()->assertSee('Interfaces Digitales')->assertDontSee('Diseño de Interfaces');

        $p->sedes()->detach();
        $this->get($url)->assertOk()->assertDontSee('inscripcion?carrera=')->assertSee('aún no están disponibles');
        $p->update(['estado' => 'en_aprobacion']);
        $this->get($url)->assertNotFound();
        $this->get($escuela)->assertNotFound();
        $this->get('/')->assertOk()->assertDontSee('Interfaces Digitales');
    }

    public function test_el_afiche_no_publica_una_ficha_por_si_solo_y_el_enlace_sobrevive_al_cambio_de_nombre(): void
    {
        CatalogoAfiche::cargar();
        $this->get('/barberia')->assertNotFound();
        $p = Programa::where('slug_publico', 'barberia')->sole();
        $p->update(['estado' => 'activo', 'nombre' => 'Barbería Profesional']);
        $this->assertSame(['escuelas' => 0, 'carreras' => 0], CatalogoAfiche::cargar());
        $this->get('/barberia')->assertOk()->assertSee('Barbería Profesional')->assertDontSee('inscripcion?carrera=');
        $this->get('/')->assertOk()->assertSee(url('/barberia'))->assertDontSee('Titiritero');
    }
}
