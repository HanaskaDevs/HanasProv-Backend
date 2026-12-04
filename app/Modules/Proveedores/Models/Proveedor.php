<?php

namespace App\Modules\Proveedores\Models;

use App\Models\Empresa;
use App\Modules\Auth\Models\Usuario;
use App\Models\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Proveedor extends BaseModel
{
    protected $table = 'Proveedor';
    protected $primaryKey = 'Id_Proveedor';
    public $timestamps = false;

    protected $fillable = [
        'Id_Empresa', 'Id_Estado_Proveedor', 'Ruc', 'Es_Internacional', 'Clase_Contribuyente',
        'Razon_Social', 'Nombre_Comercial', 'Email', 'Telefono', 'Direccion',
        'Ciudad', 'Pagina_Web', 'Latitud', 'Longitud',
        'Representante_Legal', 'Correo_Representante', 'Telefono_Representante',
        'Contacto_Venta', 'Correo_Venta', 'Telefono_Contacto_Venta',
        'Contacto_Calidad', 'Correo_Calidad', 'Telefono_Contacto_Calidad',
        'Contacto_Contabilidad', 'Correo_Contabilidad', 'Telefono_Contabilidad',
        'Seccion_Actual', 'Porcentaje_Completado_Ficha',
        'Fecha_Registro_Documentacion', 'Fecha_Registro_Calificacion_Documentos', 'Correcciones_Pendientes', 'Fecha_Registro_Calificacion_Productos', 'Correcciones_Pendientes_Productos',
        'Estado_Calificacion_Ficha', 'Comentario_Calificacion_Ficha',
        'Calificado_Por_Ficha', 'Fecha_Calificacion_Ficha',
        'Fecha_Postulacion', 'Fecha_Aprobacion', 'Felicitacion_Bienvenida_Mostrada',
        'Felicitacion_Calificacion_Mostrada',
        'Activo', 'Creado_Por', 'Fecha_Creacion', 'Modificado_Por', 'Fecha_Modificacion',
    ];

    protected $casts = [
        // Sin este cast, activarSiCorrespondeAprobado() comparaba este
        // campo con === /!== contra constantes int (EstadoProveedor::
        // ASPIRANTE, etc.) -> el driver de SQL Server puede devolver
        // columnas int como string en PHP, así que esa comparación fallaba en
        // silencio y la función se salía antes de siquiera revisar las 3
        // condiciones. Con el cast, Eloquent siempre entrega un int real.
        'Id_Estado_Proveedor' => 'integer',
        'Activo' => 'boolean',
        // Proveedor de importaciones (04-dic-2026): su "Ruc" es la
        // identificación de su país (ver App\Shared\IdentificacionProveedor).
        'Es_Internacional' => 'boolean',
        'Latitud' => 'decimal:7',
        'Longitud' => 'decimal:7',
        'Fecha_Registro_Documentacion' => 'datetime',
        'Fecha_Registro_Calificacion_Documentos' => 'datetime',
        'Fecha_Registro_Calificacion_Productos' => 'datetime',
        'Correcciones_Pendientes_Productos' => 'boolean',
        'Correcciones_Pendientes' => 'boolean',
        'Felicitacion_Bienvenida_Mostrada' => 'boolean',
        'Felicitacion_Calificacion_Mostrada' => 'boolean',
        'Fecha_Calificacion_Ficha' => 'datetime',
        'Fecha_Postulacion' => 'datetime',
        'Fecha_Aprobacion' => 'datetime',
        // Último recordatorio de documentación incompleta (29-oct-2026, ver
        // RecordatorioDocumentacionService).
        'Fecha_Aviso_Documentacion_Incompleta' => 'datetime',
        'Fecha_Creacion' => 'datetime',
        'Fecha_Modificacion' => 'datetime',
    ];

    /**
     * Razón social y nombre comercial SIEMPRE en mayúsculas, y sin nombre
     * comercial vacío ni "N/A": si el proveedor no tiene, se usa la razón
     * social (pedido explícito del usuario, 16-oct-2026).
     *
     * Va en el evento `saving` del modelo y no en cada formulario: así vale
     * para todos los caminos que guardan un proveedor (la ficha, la edición
     * de Compras, el alta manual, la carga masiva de cuentas) y ninguno
     * puede olvidarse. Los proveedores que ya existían se corrigen con la
     * migración 2026_10_16_120000_nombres_de_proveedor_en_mayusculas.
     */
    protected static function booted(): void
    {
        static::saving(function (Proveedor $proveedor) {
            $proveedor->Razon_Social = self::enMayusculas($proveedor->Razon_Social);

            $nombreComercial = self::enMayusculas($proveedor->Nombre_Comercial);
            $proveedor->Nombre_Comercial = self::esNombreComercialVacio($nombreComercial)
                ? $proveedor->Razon_Social
                : $nombreComercial;
        });
    }

    /** Lo que se muestra cuando el proveedor todavía no tiene razón social. */
    public const NOMBRE_SIN_FICHA = 'Proveedor sin ficha completada';

    /**
     * EL nombre con que se muestra al proveedor en TODO el portal: pantallas,
     * correos, reportes y Hana (pedido explícito del usuario, 23-oct-2026).
     * Es la RAZÓN SOCIAL, no el nombre comercial ni el nombre de la persona
     * dueña del usuario. Ya existe desde la activación de la cuenta; si
     * todavía no hay (un acceso a otra empresa que no llenó la ficha), un
     * texto que lo dice.
     *
     * Usarlo siempre que haya que mostrar a un proveedor: un `Nombre_Comercial
     * ?: Razon_Social` suelto en otro lado vuelve a mostrar el comercial.
     */
    public function nombreVisible(): string
    {
        return self::nombreVisibleDe($this->Razon_Social);
    }

    /** Para filas que no son el modelo (consultas con join). */
    public static function nombreVisibleDe(?string $razonSocial): string
    {
        $razonSocial = trim((string) $razonSocial);

        return $razonSocial !== '' ? $razonSocial : self::NOMBRE_SIN_FICHA;
    }

    /** mb_ y no strtoupper: con strtoupper la "ñ" y las tildes quedaban en minúscula. */
    public static function enMayusculas(?string $texto): ?string
    {
        if ($texto === null) {
            return null;
        }

        $limpio = trim(preg_replace('/\s+/u', ' ', $texto));

        return $limpio === '' ? null : mb_strtoupper($limpio, 'UTF-8');
    }

    /** Vacío o "N/A" = no tiene nombre comercial. */
    public static function esNombreComercialVacio(?string $nombre): bool
    {
        return $nombre === null || $nombre === '' || $nombre === 'N/A';
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'Id_Empresa');
    }

    public function estado(): BelongsTo
    {
        return $this->belongsTo(EstadoProveedor::class, 'Id_Estado_Proveedor');
    }

    /**
     * Usuarios externos vinculados a este Proveedor vía Usuario_Proveedor.
     */
    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(Usuario::class, 'Usuario_Proveedor', 'Id_Proveedor', 'Id_Usuario')
            ->withPivot(['Activo', 'Id_Usuario_Proveedor'])
            ->using(\App\Modules\Auth\Models\UsuarioProveedor::class);
    }

    /**
     * Sección 2 de la Ficha: multi-select de Clase de Proveedor.
     */
    public function clases(): BelongsToMany
    {
        return $this->belongsToMany(
            ClaseProveedor::class,
            'Proveedor_Clase',
            'Id_Proveedor',
            'Id_Clase_Proveedor'
        )->withPivot(['Activo', 'Id_Proveedor_Clase']);
    }

    /**
     * Sección 3 de la Ficha: multi-select de Categoría de Productos/Servicios.
     */
    public function categoriasProducto(): BelongsToMany
    {
        return $this->belongsToMany(
            CategoriaProducto::class,
            'Proveedor_Categoria_Producto',
            'Id_Proveedor',
            'Id_Categoria_Producto'
        )->withPivot(['Activo', 'Id_Proveedor_Categoria']);
    }

    /**
     * Calificación campo-por-campo de la Ficha (admin). Ver
     * CalificacionProveedorService para el detalle de cómo se usa.
     */
    public function calificacionesCampos(): HasMany
    {
        return $this->hasMany(CalificacionCampoFicha::class, 'Id_Proveedor');
    }

   public function documentos(): HasMany
{
    return $this->hasMany(\App\Modules\Documentos_Proveedor\Models\DocumentoProveedor::class, 'Id_Proveedor');
}

    public function historialEstados(): HasMany
    {
        return $this->hasMany(HistorialEstadoProveedor::class, 'Id_Proveedor');
    }

    public function archivos(): HasMany
{
    return $this->hasMany(\App\Modules\Documentos_Proveedor\Models\Archivo::class, 'Id_Proveedor');
}

    public function aceptacionesNormativa(): HasMany
    {
        return $this->hasMany(AceptacionNormativa::class, 'Id_Proveedor');
    }

    /**
     * Aceptación de las Políticas de Hanaska al enviar la ficha a revisión.
     * null mientras el proveedor no haya completado y enviado su ficha.
     * Ver FichaProveedorService::registrarConfirmacionSiCorresponde().
     */
    public function confirmacionFicha(): HasOne
    {
        return $this->hasOne(ConfirmacionFicha::class, 'Id_Proveedor');
    }

    public function productos(): HasMany
{
    return $this->hasMany(\App\Modules\Ficha_Productos\Models\Producto::class, 'Id_Proveedor');
}

    /**
     * Estado GENERAL de la ficha, derivado de las calificaciones campo
     * por campo (ya no existe un solo "Aprobado/Rechazado" para toda la
     * ficha, se calcula a partir de calificacionesCampos):
     * - 'Rechazado': al menos un campo fue rechazado.
     * - 'Aprobado': TODOS los campos calificables ya están calificados y
     *   ninguno fue rechazado.
     * - null: todavía no se calificó nada, o está parcialmente calificada
     *   (algunos campos sí, otros no, sin ningún rechazo) -> se trata
     *   como "en revisión" en el front.
     * Requiere que 'calificacionesCampos' venga cargado (eager load),
     * si no, dispara una query lazy por cada Proveedor listado.
     */
    public function estadoGeneralCalificacionFicha(): ?string
    {
        $calificaciones = $this->calificacionesCampos;

        if ($calificaciones->isEmpty()) {
            return null;
        }

        if ($calificaciones->contains(fn (CalificacionCampoFicha $c) => $c->Estado === 'Rechazado')) {
            return 'Rechazado';
        }

        $totalCamposCalificables = count(\App\Modules\Proveedores\Services\CalificacionProveedorService::CAMPOS_SECCION1) + 2;

        if (
            $calificaciones->count() >= $totalCamposCalificables
            && $calificaciones->every(fn (CalificacionCampoFicha $c) => $c->Estado === 'Aprobado')
        ) {
            return 'Aprobado';
        }

        return null;
    }
}