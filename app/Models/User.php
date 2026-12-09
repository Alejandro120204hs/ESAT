<?php

namespace App\Models;

use App\Models\Academico\Actividad;
use App\Models\Academico\Asistencia;
use App\Models\Academico\ContactoEmergencia;
use App\Models\Academico\Curso;
use App\Models\Academico\DocenteDocumento;
use App\Models\Academico\DocentePerfil;
use App\Models\Academico\Entrega;
use App\Models\Academico\EstudianteDocumento;
use App\Models\Academico\Evaluacion;
use App\Models\Finanzas\Matricula;
use App\Models\Institucional\Sede;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\RolUsuario;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** Igual que el default de la columna: una cuenta recién creada está activa también en memoria. */
    protected $attributes = [
        'activo' => true,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'email',
        'password',
        'role',
        'sede_id',
        'telefono',
        'nombres',
        'apellidos',
        'tipo_documento',
        'fecha_expedicion',
        'departamento_expedicion',
        'lugar_expedicion',
        'numero_documento',
        'fecha_nacimiento',
        'lugar_nacimiento',
        'departamento_nacimiento',
        'pais_nacimiento',
        'genero',
        'direccion',
        'departamento_residencia',
        'ciudad_residencia',
        'profesion',
        'titulo_academico',
        'activo',
    ];

    /**
     * "name" ya no es una columna guardada: se calcula siempre a partir
     * de nombres + apellidos, para que nunca queden desincronizados.
     * Se conserva como atributo de solo lectura por compatibilidad con
     * las vistas de Breeze (login, panel de perfil).
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn () => trim("{$this->nombres} {$this->apellidos}") ?: $this->email,
        );
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => RolUsuario::class,
            'fecha_nacimiento' => 'date',
            'fecha_expedicion' => 'date',
            'activo'           => 'boolean',
            'ultimo_acceso'    => 'datetime',
            'bloqueado_en'     => 'datetime',
        ];
    }

    public function isSuperadmin(): bool
    {
        return $this->role === RolUsuario::Superadmin;
    }

    public function isAdmin(): bool
    {
        return $this->role === RolUsuario::Admin;
    }

    public function isAdminGeneral(): bool
    {
        return $this->role === RolUsuario::AdminGeneral;
    }

    public function isEstudiante(): bool
    {
        return $this->role === RolUsuario::Estudiante;
    }

    public function isDocente(): bool
    {
        return $this->role === RolUsuario::Docente;
    }

    /**
     * A dónde va este usuario tras iniciar sesión: el panel de su
     * propio rol si ya existe, o el dashboard genérico mientras se
     * construyen los demás.
     */
    public function panelUrl(): string
    {
        return match ($this->role) {
            RolUsuario::Superadmin => route('superadmin.dashboard'),
            RolUsuario::Admin      => route('admin.dashboard'),
            RolUsuario::AdminGeneral => route('general.dashboard'),
            RolUsuario::Docente    => route('docente.dashboard'),
            RolUsuario::Estudiante => route('estudiante.dashboard'),
            default => route('dashboard'),
        };
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class);
    }

    /** Clave de sesión con la sede en la que está trabajando el Admin de ESAT ("Entrar a la sede"). */
    public const SESION_SEDE = 'general.sede_id';

    /**
     * Sede con la que se está trabajando en las pantallas de la secretaría: la propia de la secretaría, o la que el
     * Admin de ESAT eligió al "Entrar a la sede" (null si todavía no eligió). Toda pantalla de la secretaría usa esta,
     * nunca sede_id directo.
     */
    public function sedeTrabajoId(): ?int
    {
        if ($this->isAdminGeneral()) {
            $id = session(self::SESION_SEDE);

            return $id ? (int) $id : null;
        }

        return $this->sede_id;
    }

    public function sedeTrabajo(): ?Sede
    {
        if (! $this->isAdminGeneral()) {
            return $this->sede;
        }
        $id = $this->sedeTrabajoId();

        return $id ? once(fn () => Sede::find($id)) : null;   // una consulta por petición
    }

    /** Datos propios del rol docente (escuela, vinculación, estado). */
    public function docentePerfil(): HasOne
    {
        return $this->hasOne(DocentePerfil::class);
    }

    /** Documentos de la contratación del docente que ya se marcaron (DocenteDocumento::LISTA; sin fila = pendiente). */
    public function documentosDocente(): HasMany
    {
        return $this->hasMany(DocenteDocumento::class, 'docente_id');
    }

    /** Programas en los que este usuario (como estudiante) está matriculado. */
    public function matriculas(): HasMany
    {
        return $this->hasMany(Matricula::class, 'estudiante_id');
    }

    /** Cursos que este usuario dicta (como docente). */
    public function cursosComoDocente(): BelongsToMany
    {
        return $this->belongsToMany(Curso::class, 'curso_docente', 'docente_id', 'curso_id');
    }

    /** Cursos en los que este usuario está inscrito (como estudiante). */
    public function cursosComoEstudiante(): BelongsToMany
    {
        return $this->belongsToMany(Curso::class, 'curso_estudiante', 'estudiante_id', 'curso_id');
    }

    /** Actividades creadas por este usuario (como docente). */
    public function actividadesCreadas(): HasMany
    {
        return $this->hasMany(Actividad::class, 'docente_id');
    }

    /** Entregas hechas por este usuario (como estudiante). */
    public function entregas(): HasMany
    {
        return $this->hasMany(Entrega::class, 'estudiante_id');
    }

    /** Evaluaciones creadas por este usuario (como docente). */
    public function evaluacionesCreadas(): HasMany
    {
        return $this->hasMany(Evaluacion::class, 'docente_id');
    }

    /** Lista de chequeo de documentos de este usuario (como estudiante). */
    public function documentos(): HasMany
    {
        return $this->hasMany(EstudianteDocumento::class, 'estudiante_id')->orderBy('id');
    }

    /** Registros de asistencia de este usuario (como estudiante). */
    public function asistencias(): HasMany
    {
        return $this->hasMany(Asistencia::class, 'estudiante_id');
    }

    /** Contacto de emergencia de este usuario (como estudiante): nombre, celular y parentesco. */
    public function contactoEmergencia(): HasOne
    {
        return $this->hasOne(ContactoEmergencia::class, 'estudiante_id');
    }
}
