<?php

namespace App\Modules\Horarios_Entrega\Models;

use App\Models\BaseModel;
use App\Modules\Auth\Models\Usuario;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un aprobador de arribos de Bodega deja sus aprobaciones a otra persona
 * entre dos fechas (18-dic-2026, pedido del usuario: "sparrales tiene día
 * libre el martes y hay pedidos para ese día, quién va a aprobar"). Mientras
 * dure, al delegado le llegan los correos de las clasificaciones del titular
 * y puede resolverlas; el titular sigue pudiendo. Ver AprobadoresArriboService.
 */
class DelegacionAprobacionArribo extends BaseModel
{
    protected $table = 'Delegacion_Aprobacion_Arribo';
    protected $primaryKey = 'Id_Delegacion_Aprobacion_Arribo';
    public $timestamps = false;

    protected $fillable = [
        'Id_Empresa', 'Id_Usuario_Titular', 'Id_Usuario_Delegado', 'Fecha_Desde', 'Fecha_Hasta',
        'Creado_Por', 'Fecha_Creacion', 'Anulado_Por', 'Fecha_Anulacion',
    ];

    protected $casts = [
        'Fecha_Desde' => 'date',
        'Fecha_Hasta' => 'date',
        'Fecha_Creacion' => 'datetime',
        'Fecha_Anulacion' => 'datetime',
    ];

    public function titular(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'Id_Usuario_Titular');
    }

    public function delegado(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'Id_Usuario_Delegado');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'Creado_Por');
    }

    /** Sin anular y cubriendo esa fecha. */
    public function scopeVigentesEl(Builder $query, CarbonInterface $fecha): Builder
    {
        $dia = $fecha->toDateString();

        return $query->whereNull('Fecha_Anulacion')
            ->whereDate('Fecha_Desde', '<=', $dia)
            ->whereDate('Fecha_Hasta', '>=', $dia);
    }

    /** Sin anular y que todavía no terminaron (vigentes hoy o por venir). */
    public function scopeActivasDesde(Builder $query, CarbonInterface $fecha): Builder
    {
        return $query->whereNull('Fecha_Anulacion')
            ->whereDate('Fecha_Hasta', '>=', $fecha->toDateString());
    }
}
