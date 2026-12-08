<?php

namespace App\Modules\Auth\Models;

use App\Models\Empresa;
use App\Modules\Proveedores\Models\Proveedor;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Usuario extends Authenticatable
{
    use Notifiable, HasApiTokens;

    protected $table = 'Usuario';
    protected $primaryKey = 'Id_Usuario';
    public $timestamps = false;

    // SOLUCIÓN: Forza el formato ISO sin guiones que SQL Server acepta en cualquier idioma/BD
    protected $dateFormat = 'Ymd H:i:s'; 

    protected $authPasswordName = 'Password_Hash';

    protected $fillable = [
        'Email', 'Password_Hash', 'Nombre_Completo', 'Cargo',
        'Telefono', 'Requiere_Cambio_Password', 'Ultimo_Acceso', 'Activo',
        'Creado_Por', 'Fecha_Creacion', 'Modificado_Por', 'Fecha_Modificacion',
        'Tipo_Usuario', 'Bloqueado_Por_Intentos', 'Fecha_Bloqueo',
        // Proveedor internacional: lo marca el personal interno (08-dic-2026).
        'Es_Internacional',
    ];

    protected $hidden = ['Password_Hash'];

    protected $casts = [
        'Activo' => 'boolean',
        'Requiere_Cambio_Password' => 'boolean',
        'Bloqueado_Por_Intentos' => 'boolean',
        'Es_Internacional' => 'boolean',
        'Fecha_Bloqueo' => 'datetime',
        'Ultimo_Acceso' => 'datetime',
        'Fecha_Creacion' => 'datetime',
        'Fecha_Modificacion' => 'datetime',
    ];

    /**
     * Proveedores vinculados a este usuario externo, vía la tabla puente
     * Usuario_Proveedor. En la práctica un usuario externo suele tener
     * un solo Proveedor activo, pero el esquema permite varios (ej. un
     * mismo proveedor con distintos contactos/usuarios).
     */
    public function proveedores(): BelongsToMany
    {
        return $this->belongsToMany(Proveedor::class, 'Usuario_Proveedor', 'Id_Usuario', 'Id_Proveedor')
            ->withPivot(['Activo', 'Id_Usuario_Proveedor'])
            ->using(UsuarioProveedor::class);
    }

    public function usuarioProveedores(): HasMany
    {
        return $this->hasMany(UsuarioProveedor::class, 'Id_Usuario');
    }

    /**
     * Atajo para el caso normal: el Proveedor principal (activo) de este
     * usuario externo, o null si todavía no tiene ninguno vinculado.
     */
    public function proveedorPrincipal(): ?Proveedor
    {
        return $this->proveedores()->wherePivot('Activo', true)->first();
    }

    public function empresas(): BelongsToMany
    {
        return $this->belongsToMany(Empresa::class, 'Usuario_Empresa', 'Id_Usuario', 'Id_Empresa')
            ->withPivot(['Id_Rol', 'Activo', 'Id_Usuario_Empresa'])
            ->using(UsuarioEmpresa::class);
    }

    public function usuarioEmpresas(): HasMany
    {
        return $this->hasMany(UsuarioEmpresa::class, 'Id_Usuario');
    }

    public function sesiones(): HasMany
    {
        return $this->hasMany(Sesion::class, 'Id_Usuario');
    }

    /**
     * El trait Notifiable, por defecto, busca $this->email (minúscula) para
     * saber a dónde mandar notificaciones por el canal "mail". Nuestra
     * columna real es "Email" (con mayúscula) -> sin este método, Eloquent
     * nunca encuentra el destinatario y el correo se "envía" sin ir a
     * ningún lado, sin lanzar ninguna excepción visible.
     */
    public function routeNotificationForMail(\Illuminate\Notifications\Notification $notification): string
    {
        return $this->Email;
    }

    /**
     * ¿Este usuario tiene el rol indicado (por nombre) en la empresa dada?
     * El vínculo Usuario_Empresa debe estar activo.
     */
    public function tieneRolEnEmpresa(int $idEmpresa, string $nombreRol): bool
    {
        return $this->usuarioEmpresas()
            ->where('Id_Empresa', $idEmpresa)
            ->where('Activo', true)
            ->whereHas('rol', fn ($q) => $q->where('Nombre_Rol', $nombreRol))
            ->exists();
    }

    public function esSistemas(int $idEmpresa): bool
    {
        return $this->tieneRolEnEmpresa($idEmpresa, 'Sistemas');
    }

    public function esAdmin(int $idEmpresa): bool
    {
        return $this->tieneRolEnEmpresa($idEmpresa, 'Admin');
    }

   public function esCompras(int $idEmpresa): bool
    {
        return $this->tieneRolEnEmpresa($idEmpresa, 'Compras');
    }
    public function bodegasAsignadas(): HasMany
    {
        return $this->hasMany(UsuarioBodega::class, 'Id_Usuario');
    }

    /**
     * Códigos de bodega (Cod_Almacen) que este usuario puede ver en
     * "Pedidos por bodega", dentro de la empresa dada. Solo tiene sentido
     * para rol Compras -> Admin/Sistemas ya ven todas las bodegas sin
     * necesidad de consultar esto.
     */
    public function codigosBodegasAsignadas(int $idEmpresa): array
    {
        return $this->bodegasAsignadas()
            ->where('Id_Empresa', $idEmpresa)
            ->where('Activo', true)
            ->pluck('Cod_Almacen')
            ->all();
    }


    /**
     * ¿Este usuario tiene rol "Sistemas" en AL MENOS UNA empresa? Se usa como
     * permiso "global" para crear/gestionar usuarios internos, gestionar
     * empresas, y ver el catálogo completo de empresas, sin importar la
     * empresa activa actual de la sesión.
     */
    public function esSistemasGlobal(): bool
    {
        return $this->usuarioEmpresas()
            ->where('Activo', true)
            ->whereHas('rol', fn ($q) => $q->where('Nombre_Rol', 'Sistemas'))
            ->exists();
    }
    public function esCalidad(int $idEmpresa): bool
    {
        return $this->tieneRolEnEmpresa($idEmpresa, 'Calidad');
    }

    /**
     * ¿Es la persona designada para resolver las solicitudes de arribo
     * tardío? Lo es quien tenga el correo de
     * portal.email_aprobacion_arribo, o sea el MISMO que recibe los avisos
     * (12-nov-2026, pedido del usuario: "al usuario vacurio@hanaska.com
     * que le salga el apartado aprobaciones de arribo").
     *
     * Es una designación por PERSONA, no por rol: esa responsabilidad es
     * de alguien en concreto y hoy esa persona tiene rol Admin, que a
     * propósito no resuelve arribos. Por eso no alcanzaba con el rol.
     *
     * Vive en el modelo y no en el Resource ni en el Service porque la
     * usan los dos: dibujar el ítem del menú (UsuarioResource) y dejar
     * entrar a la bandeja (HorarioEntregaService::
     * verificarAccesoResolverAprobacion). Así el día que esa
     * responsabilidad cambie de persona se cambia UNA variable de
     * entorno y se mueven juntos el correo, el menú y el permiso.
     */
    public function resuelveAprobacionesArribo(): bool
    {
        $configurado = trim((string) config('portal.email_aprobacion_arribo'));

        // Sin correo configurado no se le muestra ni se le permite a
        // nadie; y un proveedor nunca resuelve arribos, aunque alguien se
        // equivoque al escribir la variable de entorno.
        if ($configurado === '' || $this->Tipo_Usuario !== 'Interno') {
            return false;
        }

        return strcasecmp(trim((string) $this->Email), $configurado) === 0;
    }

    /**
     * Rol nuevo para el guardia de recepción: solo marca "el proveedor
     * arribó" en la pantalla de seguimiento del calendario de horarios
     * (ver HorarioEntregaService) -> no tiene acceso a nada más del portal.
     */
    public function esGuardia(int $idEmpresa): bool
    {
        return $this->tieneRolEnEmpresa($idEmpresa, 'Guardia');
    }

    /**
     * Rol Catálogo (29-oct-2026): mantiene los datos de los productos
     * (Catálogo de productos con sus códigos BC, Productos por proveedor y
     * Productos por revisar). Edita datos de productos, no documentos, y no
     * aprueba ni rechaza (ver ProductoService::proveedorDeTrabajo).
     */
    public function esCatalogo(int $idEmpresa): bool
    {
        return $this->tieneRolEnEmpresa($idEmpresa, 'Catálogo');
    }

    /**
     * Rol Bodega (25-nov-2026): el personal de bodega. Solo consulta Pedidos
     * (todas las bodegas, ver PedidoInternoService::obtenerBodegasPermitidas),
     * Historial de proveedores, Calendario de horarios (con Modo TV) y
     * Pedidos fuera de planificación. No cambia nada ni ve reclamos.
     */
    public function esBodega(int $idEmpresa): bool
    {
        return $this->tieneRolEnEmpresa($idEmpresa, 'Bodega');
    }

    /**
     * Rol Modo TV (11-nov-2026): la cuenta de las pantallas de TV. Solo ve
     * el calendario en Modo TV (ver HorarioEntregaService::
     * verificarAccesoOperativo) y su sesión no vence (ver esPantallaTv).
     */
    public function esModoTv(int $idEmpresa): bool
    {
        return $this->tieneRolEnEmpresa($idEmpresa, 'Modo TV');
    }

    /**
     * ¿Es una cuenta de pantalla de TV? Lo es si tiene el rol Modo TV en
     * TODAS sus empresas activas: una persona con otro rol en alguna empresa
     * no recibe una sesión eterna aunque además tenga Modo TV en otra.
     */
    public function esPantallaTv(): bool
    {
        $roles = $this->usuarioEmpresas()
            ->where('Activo', true)
            ->with('rol')
            ->get()
            ->map(fn ($ue) => $ue->rol?->Nombre_Rol);

        return $roles->isNotEmpty() && $roles->every(fn ($rol) => $rol === 'Modo TV');
    }
}
