<?php

use App\Modules\Auth\Http\Middleware\EmpresaActiva;
use App\Modules\Centro_Aprobacion\Http\Controllers\CentroAprobacionController;
use Illuminate\Support\Facades\Route;

// Centro de aprobación (15-dic-2026): la bandeja única de quien califica.
// Solo personal interno; cada service verifica el rol (Calidad, Admin y
// Sistemas califican todo; Compras, solo las fichas).
Route::prefix('centro-aprobacion')
    ->middleware(['auth:sanctum', EmpresaActiva::class])
    ->group(function () {
        Route::get('/panorama', [CentroAprobacionController::class, 'panorama']);
        Route::get('/documentos', [CentroAprobacionController::class, 'documentos']);
        Route::get('/productos', [CentroAprobacionController::class, 'productos']);
        Route::get('/fichas', [CentroAprobacionController::class, 'fichas']);

        // Aprobar varios de una vez. Rechazar no va por lote: cada rechazo
        // lleva su motivo y sigue pasando por las rutas de calificación.
        Route::post('/documentos/aprobar', [CentroAprobacionController::class, 'aprobarDocumentos']);
        Route::post('/productos/aprobar', [CentroAprobacionController::class, 'aprobarProductos']);

        // Lectura asistida: con límite propio por usuario, porque cada
        // lectura nueva cuesta dinero (además del tope mensual del service).
        Route::post('/documentos/{documentoProveedor}/lectura', [CentroAprobacionController::class, 'leerDocumento'])
            ->whereNumber('documentoProveedor')
            ->middleware('throttle:40,1');
    });
