<?php

use App\Modules\Auth\Http\Middleware\EmpresaActiva;
use App\Modules\Horarios_Entrega\Http\Controllers\HistorialEntregasController;
use App\Modules\Horarios_Entrega\Http\Controllers\HorarioEntregaController;
use App\Modules\Horarios_Entrega\Http\Controllers\IntegracionBcHorariosController;
use App\Modules\Horarios_Entrega\Http\Middleware\TokenIntegracionBc;
use Illuminate\Support\Facades\Route;

/**
 * Calendario de Horarios de Entrega de Proveedores (Perecibles / No
 * Perecibles / Fruver). Ver el catálogo con GET /horarios-entrega es para
 * Sistemas, Admin, Compras y Calidad, y los mismos cuatro lo gestionan
 * (crear/editar/borrar) -> el service es el que corta el acceso,
 * estas rutas no filtran por rol.
 *
 * '/mios', '/proveedores', '/hoy' y '/aprobaciones' van ANTES de rutas con
 * {horario} por legibilidad, mismo criterio que Auditorías/routes.php.
 *
 * '/hoy' es el seguimiento EN VIVO de hoy (Modo TV y la pantalla de
 * Guardia/Calidad); marcar-arribo/solicitar-aprobacion son las 2 acciones
 * que dispara una persona -> En_Recepcion/Recibido ya NO se marcan a mano,
 * los pone SincronizarEstadosSighCommand leyendo SIGH (ver
 * HorarioEntregaService).
 *
 * '/aprobaciones' es la bandeja para resolver solicitudes de arribo tardío
 * (Rechazado -> pidió aprobación). Desde el 18-dic-2026 la resuelve Bodega
 * según la clasificación (ver AprobadoresArriboService).
 */
Route::prefix('horarios-entrega')
    ->middleware(['auth:sanctum', EmpresaActiva::class])
    ->group(function () {
        Route::get('/', [HorarioEntregaController::class, 'index']);
        Route::get('/mios', [HorarioEntregaController::class, 'mios']);
        Route::get('/proveedores', [HorarioEntregaController::class, 'proveedores']);
        Route::get('/hoy', [HorarioEntregaController::class, 'hoy']);
        // Segmento fijo: va antes de cualquier comodín, si no 'config-anuncios'
        // entraría por el {horario} y buscaría un horario con ese id.
        Route::get('/config-anuncios', [HorarioEntregaController::class, 'configAnuncios']);
        // Audio de un anuncio (voz generada en el servidor, para las TVs).
        // Con límite propio: cada frase nueva hace trabajar a Piper.
        Route::get('/anuncio-audio', [HorarioEntregaController::class, 'anuncioAudio'])
            ->middleware('throttle:60,1');
        // Pedidos fuera de planificación de la semana (19-nov-2026), solo lectura.
        Route::get('/fuera-planificacion', [HorarioEntregaController::class, 'fueraPlanificacion']);
        Route::get('/aprobaciones', [HorarioEntregaController::class, 'solicitudesPendientes']);
        // 18-dic-2026: resueltas de hoy, delegaciones y quién aprueba.
        Route::get('/aprobaciones/resueltas', [HorarioEntregaController::class, 'solicitudesResueltas']);
        Route::get('/aprobaciones/delegaciones', [HorarioEntregaController::class, 'delegaciones']);
        Route::post('/aprobaciones/delegaciones', [HorarioEntregaController::class, 'crearDelegacion']);
        Route::delete('/aprobaciones/delegaciones/{delegacion}', [HorarioEntregaController::class, 'anularDelegacion'])
            ->whereNumber('delegacion');
        Route::get('/aprobaciones/configuracion', [HorarioEntregaController::class, 'configuracionAprobadores']);
        Route::put('/aprobaciones/configuracion', [HorarioEntregaController::class, 'guardarConfiguracionAprobadores']);
        Route::post('/aprobaciones/{solicitud}/aprobar', [HorarioEntregaController::class, 'aprobarSolicitud']);
        Route::post('/aprobaciones/{solicitud}/rechazar', [HorarioEntregaController::class, 'rechazarSolicitud']);
        // Carga masiva desde Excel (Sistemas). Segmento fijo, antes de {horario}.
        Route::post('/carga-masiva', [HorarioEntregaController::class, 'cargaMasiva']);
        Route::post('/', [HorarioEntregaController::class, 'store']);
        Route::put('/{horario}', [HorarioEntregaController::class, 'update']);
        Route::delete('/{horario}', [HorarioEntregaController::class, 'destroy']);
        Route::get('/{horario}/pedidos-del-dia', [HorarioEntregaController::class, 'pedidosDelDia']);
        Route::post('/{horario}/marcar-arribo', [HorarioEntregaController::class, 'marcarArribo']);
        // Salida del proveedor (22-dic-2026): marcar y deshacer la de hoy.
        Route::post('/{horario}/marcar-salida', [HorarioEntregaController::class, 'marcarSalida'])
            ->whereNumber('horario');
        Route::post('/{horario}/deshacer-salida', [HorarioEntregaController::class, 'deshacerSalida'])
            ->whereNumber('horario');
        Route::post('/{horario}/solicitar-aprobacion', [HorarioEntregaController::class, 'solicitarAprobacion']);
    });

/**
 * Integración con Business Central (09-nov-2026): sin Sanctum ni empresa
 * activa de sesión. Token compartido en la cabecera X-Integracion-Token y
 * la empresa en el cuerpo/query (empresa_bc). Lo que escribe pasa por el
 * mismo CargaMasivaHorariosService que el Excel de la pantalla.
 */
Route::prefix('integraciones/bc/horarios-entrega')
    ->middleware([TokenIntegracionBc::class])
    ->group(function () {
        Route::get('/', [IntegracionBcHorariosController::class, 'index']);
        Route::post('/carga-masiva', [IntegracionBcHorariosController::class, 'cargaMasiva']);
    });

/**
 * Pedidos fuera de planificación desde Business Central (19-nov-2026): mismo
 * token y misma empresa que el calendario. Ver FueraPlanificacionService.
 */
Route::prefix('integraciones/bc/fuera-planificacion')
    ->middleware([TokenIntegracionBc::class])
    ->group(function () {
        Route::get('/', [IntegracionBcHorariosController::class, 'fueraPlanificacion']);
        Route::post('/', [IntegracionBcHorariosController::class, 'sincronizarFueraPlanificacion']);
    });

/**
 * Reporte "Historial de proveedores" (12-nov-2026): historia de entregas
 * con la hora citada, la hora real de arribo y el atraso, hasta 3 meses.
 * Solo lectura, para Sistemas, Admin y Compras (lo verifica
 * HistorialEntregasService::verificarAcceso).
 *
 * Cuelga de /reportes, como el historial de reclamos: en el portal se
 * entra desde el área Reportes, aunque el código viva en este módulo.
 */
Route::prefix('reportes/historial-proveedores')
    ->middleware(['auth:sanctum', EmpresaActiva::class])
    ->group(function () {
        Route::get('/', [HistorialEntregasController::class, 'index']);
    });
