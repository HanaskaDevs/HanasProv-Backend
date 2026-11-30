<?php

namespace App\Modules\Ficha_Productos\Models;

use Illuminate\Database\Eloquent\Model;

class TipoDocumentoProducto extends Model
{
    protected $table = 'Tipo_Documento_Producto';
    protected $primaryKey = 'Id_Tipo_Documento_Producto';
    public $timestamps = false;

    protected $fillable = [
        'Nombre_Documento', 'Carpeta_Slug', 'Codigo_Archivo', 'Obligatorio',
        'Permite_Multiples', 'Requiere_Fecha_Caducidad', 'Activo',
    ];

    protected $casts = [
        'Obligatorio' => 'boolean',
        'Permite_Multiples' => 'boolean',
        'Requiere_Fecha_Caducidad' => 'boolean',
        'Activo' => 'boolean',
    ];

    /**
     * Documentos que en un producto FRUVER dejan de ser obligatorios
     * (22-oct-2026): la Notificación sanitaria o Certificado de Inscripción
     * de alimentos. Se identifica por Codigo_Archivo porque el nombre se
     * edita desde el catálogo.
     */
    public const CODIGOS_OPCIONALES_EN_FRUVER = ['NSANITARIA'];

    /**
     * Documentos obligatorios que igual se pueden ELIMINAR, no solo
     * reemplazar (30-nov-2026, pedido del usuario): el Análisis de producto.
     * Que sea obligatorio sigue valiendo para registrar el producto: si se
     * borra, el producto queda incompleto y no se puede enviar a revisión
     * hasta subir otro. La Ficha técnica sigue sin poder borrarse.
     */
    public const CODIGOS_ELIMINABLES_AUNQUE_OBLIGATORIOS = ['AP'];

    public function seEliminaAunqueSeaObligatorio(): bool
    {
        return in_array($this->Codigo_Archivo, self::CODIGOS_ELIMINABLES_AUNQUE_OBLIGATORIOS, true);
    }

    /** ¿Se puede borrar del todo un documento de este tipo en un producto de esta categoría? */
    public function sePuedeEliminarPara(?string $clasificacion): bool
    {
        return ! $this->esObligatorioPara($clasificacion) || $this->seEliminaAunqueSeaObligatorio();
    }

    /**
     * ¿Este documento es obligatorio para un producto de esta categoría?
     *
     * Es la ÚNICA regla: la usan el registro, la confirmación de
     * correcciones, el borrado y las pantallas (que la reciben ya resuelta
     * en 'obligatorio_en_fruver').
     */
    public function esObligatorioPara(?string $clasificacion): bool
    {
        if (! $this->Obligatorio) {
            return false;
        }

        return ! ($clasificacion === Producto::FRUVER && $this->esOpcionalEnFruver());
    }

    public function esOpcionalEnFruver(): bool
    {
        return in_array($this->Codigo_Archivo, self::CODIGOS_OPCIONALES_EN_FRUVER, true);
    }
}