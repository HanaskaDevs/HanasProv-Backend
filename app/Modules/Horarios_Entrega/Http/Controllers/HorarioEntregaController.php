<?php

namespace App\Modules\Horarios_Entrega\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaProveedor;
use App\Modules\Horarios_Entrega\Services\AnuncioVozAudioService;
use App\Modules\Horarios_Entrega\Services\AprobadoresArriboService;
use App\Modules\Horarios_Entrega\Services\CargaMasivaHorariosService;
use App\Modules\Horarios_Entrega\Services\FueraPlanificacionService;
use App\Modules\Horarios_Entrega\Services\HorarioEntregaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Calendario de Horarios de Entrega de Proveedores. Los permisos
 * (lectura y gestión: Sistemas/Admin/Compras/Calidad;
 * cambios de estado: Guardia/Sistemas/Calidad; resolver solicitudes de
 * aprobación: Bodega por clasificación y sus delegados, con Sistemas de
 * respaldo, ver AprobadoresArriboService) los valida el service, no estas
 * rutas -> mismo criterio que Auditorías.
 */
class HorarioEntregaController extends Controller
{
    public function __construct(
        protected HorarioEntregaService $servicio,
        protected CargaMasivaHorariosService $cargaMasiva,
        protected FueraPlanificacionService $fueraPlanificacion,
        protected AprobadoresArriboService $aprobadores
    ) {
    }

    private function idEmpresa(Request $request): int
    {
        return (int) $request->attributes->get('id_empresa_activa');
    }

    public function index(Request $request): JsonResponse
    {
        $clasificacion = $request->query('clasificacion');

        return response()->json(
            $this->servicio->listar($request->user(), $this->idEmpresa($request), $clasificacion)
        );
    }

    /**
     * Sección "Pedidos fuera de planificación" (19-nov-2026): los turnos de
     * esta semana y las ventanas. Solo lectura; se agendan en BC.
     */
    public function fueraPlanificacion(Request $request): JsonResponse
    {
        $clasificacion = $request->validate([
            'clasificacion' => ['nullable', 'in:'.implode(',', HorarioEntregaProveedor::CLASIFICACIONES)],
        ])['clasificacion'] ?? null;

        return response()->json(
            $this->fueraPlanificacion->semana($request->user(), $this->idEmpresa($request), $clasificacion)
        );
    }

    /** Calendario propio del proveedor logueado (sección Pedidos). */
    public function mios(Request $request): JsonResponse
    {
        return response()->json(
            $this->servicio->misHorarios($request->user(), $this->idEmpresa($request))
        );
    }

    public function proveedores(Request $request): JsonResponse
    {
        return response()->json(
            $this->servicio->proveedoresDisponibles($request->user(), $this->idEmpresa($request))
        );
    }

    /**
     * Carga masiva desde Excel (solo Sistemas). Con confirmar = false es
     * una vista previa que no escribe nada; con true, aplica.
     */
    public function cargaMasiva(Request $request): JsonResponse
    {
        // Desde el 10-nov-2026 el calendario se administra desde BC: la carga
        // masiva de la PANTALLA se corta aquí (la de la integración con BC va
        // por IntegracionBcHorariosController y no pasa por este método).
        $this->servicio->verificarEdicionDesdePortal();

        $datos = $request->validate([
            'identificador' => ['required', 'string'],
            'confirmar' => ['sometimes', 'boolean'],
            'filas' => ['present', 'array'],
            'filas.*' => ['array'],
        ]);

        return response()->json($this->cargaMasiva->procesar(
            $request->user(),
            $this->idEmpresa($request),
            $datos['identificador'],
            $datos['filas'],
            $request->boolean('confirmar')
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $horario = $this->servicio->crear($request->user(), $this->idEmpresa($request), $request->all());

        return response()->json($horario, 201);
    }

    public function update(Request $request, HorarioEntregaProveedor $horario): JsonResponse
    {
        $horario = $this->servicio->actualizar($request->user(), $this->idEmpresa($request), $horario, $request->all());

        return response()->json($horario);
    }

    public function destroy(Request $request, HorarioEntregaProveedor $horario): JsonResponse
    {
        $this->servicio->eliminar($request->user(), $this->idEmpresa($request), $horario);

        return response()->json(['message' => 'Horario eliminado correctamente.']);
    }

    /** Seguimiento en vivo de hoy (Modo TV y pantalla de Guardia/Calidad). */
    public function hoy(Request $request): JsonResponse
    {
        $clasificacion = $request->query('clasificacion');

        // Solo el Modo TV lo manda (ver listarDeHoy): necesita ver el
        // estado Recibido para poder anunciarlo por voz. Seguimiento de
        // hoy no lo manda y sigue recibiendo la lista sin los recibidos.
        $incluirRecibidos = $request->boolean('incluir_recibidos');

        // También solo el Modo TV (04-nov-2026): deja afuera a los proveedores
        // sin pedidos registrados en los últimos 7 días.
        $soloConPedidos = $request->boolean('solo_con_pedidos');

        return response()->json(
            $this->servicio->listarDeHoy(
                $request->user(),
                $this->idEmpresa($request),
                $clasificacion,
                $incluirRecibidos,
                $soloConPedidos
            )
        );
    }

    /**
     * Interruptor de los anuncios por voz, para el Modo TV.
     *
     * Va acá y no en /configuraciones porque lo tiene que poder LEER
     * cualquiera que abra el Modo TV (Guardia, Compras, Calidad...), no
     * solo Sistemas. Escribirlo sí es exclusivo de Sistemas, y eso vive
     * en el módulo Configuraciones (ver AnunciosVozController).
     */
    public function configAnuncios(Request $request): JsonResponse
    {
        $this->servicio->verificarAccesoOperativo($request->user(), $this->idEmpresa($request));

        return response()->json(['voz_activa' => $this->servicio->anunciosVozActivos()]);
    }

    /**
     * Audio (WAV) de una frase de anuncio, para los navegadores sin voz
     * propia: el de las Smart TV (ver config/anuncios_voz.php). Lo pide quien
     * puede abrir el Modo TV.
     */
    public function anuncioAudio(Request $request, AnuncioVozAudioService $voz): BinaryFileResponse
    {
        $this->servicio->verificarAccesoOperativo($request->user(), $this->idEmpresa($request));

        $datos = $request->validate([
            'texto' => ['required', 'string', 'max:'.config('anuncios_voz.max_caracteres')],
        ]);

        return response()->file($voz->rutaAudio($datos['texto']), [
            'Content-Type' => 'audio/wav',
            // Es siempre el mismo audio para el mismo texto.
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** Pedidos que ese proveedor debe entregar HOY (modal de seguimiento). */
    public function pedidosDelDia(Request $request, HorarioEntregaProveedor $horario): JsonResponse
    {
        return response()->json(
            $this->servicio->pedidosDelDia($request->user(), $this->idEmpresa($request), $horario)
        );
    }

    public function marcarArribo(Request $request, HorarioEntregaProveedor $horario): JsonResponse
    {
        return response()->json(
            $this->servicio->marcarArribo($request->user(), $this->idEmpresa($request), $horario)
        );
    }

    /**
     * El Guardia marca la salida del proveedor (22-dic-2026). Recibe el id
     * como número y el service lo busca: sin binding implícito, así un id
     * inexistente sin sesión da 401 y no 404.
     */
    public function marcarSalida(Request $request, int $horario): JsonResponse
    {
        return response()->json(
            $this->servicio->marcarSalida($request->user(), $this->idEmpresa($request), $horario)
        );
    }

    /** Deshace la salida de hoy marcada por error (22-dic-2026). */
    public function deshacerSalida(Request $request, int $horario): JsonResponse
    {
        return response()->json(
            $this->servicio->deshacerSalida($request->user(), $this->idEmpresa($request), $horario)
        );
    }

    /** El Guardia pide aprobación de un arribo tardío (horario Rechazado). */
    public function solicitarAprobacion(Request $request, HorarioEntregaProveedor $horario): JsonResponse
    {
        $solicitud = $this->servicio->solicitarAprobacion($request->user(), $this->idEmpresa($request), $horario);

        return response()->json($solicitud, 201);
    }

    /** Bodega: solicitudes de arribo de hoy por resolver que le tocan. */
    public function solicitudesPendientes(Request $request): JsonResponse
    {
        return response()->json(
            $this->servicio->listarSolicitudesPendientes($request->user(), $this->idEmpresa($request))
        );
    }

    /** Las de hoy que ya resolvió alguien ("ya la aprobó X"). */
    public function solicitudesResueltas(Request $request): JsonResponse
    {
        return response()->json(
            $this->servicio->listarSolicitudesResueltasHoy($request->user(), $this->idEmpresa($request))
        );
    }

    public function aprobarSolicitud(Request $request, int $solicitud): JsonResponse
    {
        $resultado = $this->servicio->aprobarSolicitud($request->user(), $this->idEmpresa($request), $solicitud);

        return response()->json($resultado);
    }

    public function rechazarSolicitud(Request $request, int $solicitud): JsonResponse
    {
        // La columna es de 250 caracteres.
        $datos = $request->validate(['motivo' => ['nullable', 'string', 'max:250']]);

        $resultado = $this->servicio->rechazarSolicitud(
            $request->user(),
            $this->idEmpresa($request),
            $solicitud,
            $datos['motivo'] ?? null
        );

        return response()->json($resultado);
    }

    /** Delegaciones de las aprobaciones de arribo (18-dic-2026). */
    public function delegaciones(Request $request): JsonResponse
    {
        return response()->json($this->aprobadores->panelDelegaciones($request->user(), $this->idEmpresa($request)));
    }

    public function crearDelegacion(Request $request): JsonResponse
    {
        $delegacion = $this->aprobadores->crearDelegacion($request->user(), $this->idEmpresa($request), $request->all());

        return response()->json(['id_delegacion' => $delegacion->Id_Delegacion_Aprobacion_Arribo], 201);
    }

    public function anularDelegacion(Request $request, int $delegacion): JsonResponse
    {
        $this->aprobadores->anularDelegacion($request->user(), $this->idEmpresa($request), $delegacion);

        return response()->json(['anulada' => true]);
    }

    /** Quién aprueba cada clasificación y la lista de supervisores (Sistemas). */
    public function configuracionAprobadores(Request $request): JsonResponse
    {
        return response()->json($this->aprobadores->configuracion($request->user(), $this->idEmpresa($request)));
    }

    public function guardarConfiguracionAprobadores(Request $request): JsonResponse
    {
        return response()->json(
            $this->aprobadores->guardarConfiguracion($request->user(), $this->idEmpresa($request), $request->all())
        );
    }
}
