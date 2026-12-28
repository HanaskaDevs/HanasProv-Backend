<?php

namespace App\Modules\Configuraciones\Models;

use App\Models\BaseModel;

/**
 * Una pieza del banner informativo: una imagen o un video, con su texto.
 * El interruptor general y el título del banner viven en Configuracion.
 *
 * Desde el 28-dic-2026 cada pieza es también una noticia de la pestaña
 * Noticias (En_Noticias, Noticia_*): ver NoticiaService.
 */
class BannerInformativo extends BaseModel
{
    protected $table = 'Banner_Informativo';

    protected $primaryKey = 'Id_Banner_Informativo';

    public $timestamps = false;

    protected $fillable = [
        'Orden',
        'Titulo',
        'Descripcion',
        'Ruta_Media',
        'Tipo_Media',
        'Activo',
        'En_Noticias',
        'Noticia_Titulo',
        'Noticia_Resumen',
        'Noticia_Categoria',
        'Noticia_Texto',
        'Noticia_Fecha',
        'Creado_Por',
        'Fecha_Creacion',
        'Modificado_Por',
        'Fecha_Modificacion',
    ];

    protected $casts = [
        'Activo' => 'boolean',
        'En_Noticias' => 'boolean',
    ];

    /**
     * Categorías de la revista. La clave se guarda; la etiqueta y el color
     * los pone la pantalla (src/modules/noticias). Son pocas a propósito:
     * sirven para filtrar, y con muchas nadie sabe cuál elegir.
     */
    public const CATEGORIAS_NOTICIA = ['novedades', 'comunicados', 'operacion', 'calidad', 'eventos'];
}
