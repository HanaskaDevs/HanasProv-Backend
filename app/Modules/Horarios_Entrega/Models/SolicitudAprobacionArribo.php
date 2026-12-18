<?php

namespace App\Modules\Horarios_Entrega\Models;

use App\Models\BaseModel;
use App\Modules\Auth\Models\Usuario;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un horario cayó a Rechazado (pasaron los
 * config('portal.minutos_atrasado_a_rechazado') minutos sin que el Guardia
 * marque arribo) y el Guardia pidió que igual se registre, porque el
 * proveedor sí llegó -> queda pendiente hasta que Bodega la apruebe o
 * rechace desde el portal (desde el 18-dic-2026; antes Calidad y Valeria
 * Acurio). Ver HorarioEntregaService::solicitarAprobacion/aprobarSolicitud/
 * rechazarSolicitud y AprobadoresArriboService.
 */
class SolicitudAprobacionArribo extends BaseModel
{
    protected $table = 'Solicitud_Aprobacion_Arribo';
    protected $primaryKey = 'Id_Solicitud_Aprobacion_Arribo';
    public $timestamps = false;

    protected $fillable = [
        'Id_Horario_Entrega_Proveedor', 'Fecha', 'Solicitado_Por', 'Fecha_Solicitud',
        'Estado', 'Resuelto_Por', 'Fecha_Resolucion', 'Comentario_Resolucion', 'Clasificaciones',
    ];

    /**
     * Clasificaciones de los turnos que cubre (deciden quién la resuelve).
     * Las solicitudes de antes del 18-dic-2026 no las guardaban: se usa la
     * del turno.
     *
     * @return list<string>
     */
    public function clasificaciones(): array
    {
        $guardadas = array_values(array_filter(array_map('trim', explode(',', (string) $this->Clasificaciones))));

        if ($guardadas !== []) {
            return $guardadas;
        }

        $delTurno = $this->horario?->Clasificacion;

        return $delTurno ? [$delTurno] : [];
    }

    protected $casts = [
        'Fecha' => 'date',
        'Fecha_Solicitud' => 'datetime',
        'Fecha_Resolucion' => 'datetime',
    ];

    public function horario(): BelongsTo
    {
        return $this->belongsTo(HorarioEntregaProveedor::class, 'Id_Horario_Entrega_Proveedor');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'Solicitado_Por');
    }

    public function resolutor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'Resuelto_Por');
    }
}
