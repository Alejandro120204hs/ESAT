<?php

namespace App\Models\Academico;

use Illuminate\Support\Str;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Escuela extends Model
{
    protected $fillable = ['nombre', 'sigla'];

    public function programas(): HasMany
    {
        return $this->hasMany(Programa::class);
    }

    /** Tres primeras letras del nombre (sin tildes ni palabras de enlace) y un número si ya existe: la misma regla de la secretaría. */
    public static function siglaLibre(string $nombre): string
    {
        $palabras = array_values(array_filter(
            explode(' ', Str::upper(Str::ascii($nombre))),
            fn ($w) => ! in_array($w, ['DE', 'DEL', 'LA', 'LAS', 'LOS', 'Y', 'E', 'EN', 'ESCUELA'], true)
        ));
        $base = substr(preg_replace('/[^A-Z]/', '', $palabras[0] ?? 'ESC'), 0, 3) ?: 'ESC';
        $sigla = $base;
        for ($n = 2; Escuela::where('sigla', $sigla)->exists(); $n++) {
            $sigla = substr($base, 0, 2).$n;
        }

        return $sigla;
    }
}
