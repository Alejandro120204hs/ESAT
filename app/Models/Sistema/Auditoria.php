<?php

namespace App\Models\Sistema;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Auditoria extends Model
{
    // La tabla solo tiene created_at (ver migración), sin updated_at.
    const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'sede_id',
        'accion',
        'entidad_tipo',
        'entidad_id',
        'descripcion',
    ];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Deja constancia de una acción del usuario autenticado.
     * $accion: crear | editar | eliminar | activar | desactivar
     */
    public static function registrar(string $accion, Model $entidad, string $descripcion, ?int $sedeId = null): self
    {
        return static::create([
            'user_id'      => auth()->id(),
            // La sede de lo que se cambió cuando el Admin actúa desde el panel general; si no, la de quien actúa (la del
            // administrativo o la que eligió el Admin con "Entrar a la sede"). En el panel general sin sede: de todo ESAT. Antes
            // la cuota del sistema o una carrera quedaban en la última sede a la que entró el Admin (auditoría general, AG17)
            'sede_id'      => $sedeId ?? (request()->routeIs('general.*') ? null : auth()->user()?->sedeTrabajoId()),
            'accion'       => $accion,
            'entidad_tipo' => class_basename($entidad),
            'entidad_id'   => $entidad->getKey(),
            'descripcion'  => $descripcion,
        ]);
    }
}
