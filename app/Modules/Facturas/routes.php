<?php

use App\Modules\Auth\Http\Middleware\EmpresaActiva;
use App\Modules\Facturas\Http\Controllers\FacturaProveedorController;
use Illuminate\Support\Facades\Route;

// Facturas y notas de crédito del proveedor (15-dic-2026). Solo lectura y
// solo para el proveedor: el service rechaza a los usuarios internos.
Route::prefix('facturas')
    ->middleware(['auth:sanctum', EmpresaActiva::class])
    ->group(function () {
        Route::get('/pendientes', [FacturaProveedorController::class, 'pendientes']);
        Route::get('/pagadas', [FacturaProveedorController::class, 'pagadas']);
    });
