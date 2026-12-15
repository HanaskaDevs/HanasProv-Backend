<?php

namespace App\Modules\Facturas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Facturas\Services\FacturasProveedorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class FacturaProveedorController extends Controller
{
    public function __construct(protected FacturasProveedorService $facturas) {}

    /** Pestaña "Pendientes de pago": todo lo que tiene saldo, sin importar la fecha. */
    public function pendientes(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'actualizar' => ['nullable', 'boolean'],
        ]);

        return response()->json($this->facturas->consultar(
            $request->user(),
            (int) $request->attributes->get('id_empresa_activa'),
            FacturasProveedorService::VISTA_PENDIENTES,
            actualizar: (bool) ($datos['actualizar'] ?? false),
        ));
    }

    /**
     * Pestaña "Pagadas": por fecha de pago. Sin fechas, los últimos días
     * de config portal.facturas.dias_pagadas.
     */
    public function pagadas(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'actualizar' => ['nullable', 'boolean'],
        ], [
            'desde.date_format' => 'Indique la fecha completa: día, mes y año.',
            'hasta.date_format' => 'Indique la fecha completa: día, mes y año.',
            'hasta.after_or_equal' => 'La fecha "hasta" no puede ser anterior a la fecha "desde".',
        ]);

        // El tope de rango se valida acá y no en el service: cada fila le
        // cuesta tiempo a Business Central, y un rango de varios años de un
        // proveedor grande dejaría la pantalla esperando.
        $maximo = (int) config('portal.facturas.max_dias_rango');
        $hasta = Carbon::parse($datos['hasta'] ?? now()->toDateString());
        $desde = isset($datos['desde'])
            ? Carbon::parse($datos['desde'])
            : $hasta->copy()->subDays((int) config('portal.facturas.dias_pagadas'));

        if ($desde->diffInDays($hasta) > $maximo) {
            throw ValidationException::withMessages([
                'desde' => ["Consulte como máximo {$maximo} días por vez."],
            ]);
        }

        return response()->json($this->facturas->consultar(
            $request->user(),
            (int) $request->attributes->get('id_empresa_activa'),
            FacturasProveedorService::VISTA_PAGADAS,
            $desde->toDateString(),
            $hasta->toDateString(),
            (bool) ($datos['actualizar'] ?? false),
        ));
    }
}
