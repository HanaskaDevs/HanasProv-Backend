<?php

namespace App\Modules\Horarios_Entrega\Services;

use App\Models\Empresa;
use App\Modules\Auth\Models\Usuario;
use App\Modules\Configuraciones\Models\Configuracion;
use App\Modules\Horarios_Entrega\Mail\SolicitudAprobacionArriboMail;
use App\Modules\Horarios_Entrega\Mail\SolicitudArriboResueltaMail;
use App\Modules\Horarios_Entrega\Notifications\ArriboProveedorNotification;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaEstadoDiario;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaProveedor;
use App\Modules\Horarios_Entrega\Models\SolicitudAprobacionArribo;
use App\Modules\Pedidos\Models\PedidoCompra;
use App\Modules\Proveedores\Models\Proveedor;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Calendario de Horarios de Entrega de Proveedores.
 *
 * VEN y GESTIONAN (CRUD) el calendario Sistemas, Admin, Compras y Calidad
 * (Calidad tiene acceso total desde el 16-oct-2026, pedido explícito del
 * usuario). Ver verificarAccesoLectura y verificarAccesoGestion.
 *
 * El "Código Proveedor" que pide el usuario es el código BC
 * (BC_Ficha_Proveedor.Nro_Proveedor), NO se guarda en esta tabla: se
 * resuelve en caliente con el mismo join que ya usa
 * ProductoService::sincronizarDesdeBC (Empresa.Empresa_BC +
 * Proveedor.Ruc = BC_Ficha_Proveedor.Nro_Identificacion). Así, si el
 * proveedor cambia de RUC o BC actualiza su ficha, el calendario no queda
 * con un código viejo guardado a mano.
 *
 * FLUJO DE ESTADOS (revisión completa, pedido explícito del usuario, "como
 * funcionaría un aeropuerto" + aprobación de arribos tardíos):
 *
 *   Programado -> Atrasado (ya pasó Hora_Llegada, el Guardia no marcó nada)
 *       -> Rechazado (pasaron config('portal.minutos_atrasado_a_rechazado'),
 *          30 min por defecto, sin que el Guardia marque arribo)
 *
 *   Desde Programado/Atrasado: el Guardia marca arribo directo -> Arribo.
 *   Desde Rechazado: el Guardia YA NO puede marcar arribo directo -> solo
 *       puede mandar una Solicitud_Aprobacion_Arribo, que le llega a Bodega
 *       según la clasificación (18-dic-2026, ver AprobadoresArriboService;
 *       antes era Calidad / Valeria Acurio). Si la aprueban, recién ahí pasa
 *       a Arribo (con la Hora_Arribo_Real = el momento en que el Guardia
 *       mandó la solicitud, no el momento de la aprobación). Si la
 *       rechazan, el horario queda Rechazado en firme. Vale la primera
 *       respuesta.
 *
 *   Arribo -> En_Recepcion -> Recibido: estos 2 pasos YA NO se marcan a
 *       mano (antes lo hacía Compras) -> los dispara en automático
 *       SincronizarEstadosSighCommand, leyendo SIGH (servidor 192.168.1.135,
 *       conexión sqlsrv_sigh, solo lectura):
 *         - En_Recepcion: con el PRIMER producto escaneado en WMS
 *           (WMS.dbo.tmpRecepcion) de un pedido del proveedor ese día.
 *         - Recibido: cuando WMS cierra la recepción (ingreso en
 *           SIGH.DocumentoInv, EstadoPedido = 'N') de TODOS los pedidos
 *           que empezaron a recibirse ese día; la hora es la del último.
 *         (12-nov-2026; antes las dos horas eran la del cierre. Ver
 *         SincronizacionSighService::recepcionesEnWms.)
 *       Se reusan Hora_Entregado_Real/Marcado_Entregado_Por para "Recibido"
 *       (Marcado_Entregado_Por queda NULL: lo puso el job, no una persona).
 */
class HorarioEntregaService
{
    private const ORDEN_DIAS = [
        'Lunes' => 1, 'Martes' => 2, 'Miercoles' => 3, 'Jueves' => 4,
        'Viernes' => 5, 'Sabado' => 6, 'Domingo' => 7,
    ];

    // Carbon::dayOfWeek: 0 = Domingo .. 6 = Sábado (igual que
    // Date.getDay() en el front, ver ModoTvHorariosPage/HOY_A_DIA).
    private const DIA_POR_INDICE = [
        0 => 'Domingo', 1 => 'Lunes', 2 => 'Martes', 3 => 'Miercoles',
        4 => 'Jueves', 5 => 'Viernes', 6 => 'Sabado',
    ];

    public const ESTADO_PROGRAMADO = 'Programado';
    public const ESTADO_ATRASADO = 'Atrasado';
    public const ESTADO_RECHAZADO = 'Rechazado';
    public const ESTADO_ARRIBO = 'Arribo';
    public const ESTADO_EN_RECEPCION = 'En_Recepcion';
    public const ESTADO_RECIBIDO = 'Recibido';

    /**
     * El proveedor tiene horario hoy pero NINGUNA orden de compra con entrega
     * hoy (04-dic-2026, pedido del usuario): no se lo muestra como Atrasado,
     * Rechazado ni "No llegó", porque no tenía nada que traer. Solo lo pone
     * listarDeHoy y solo cuando BC lo confirma (ver PedidosDelDiaService).
     */
    public const ESTADO_SIN_PEDIDO = 'Sin_Pedido';

    /** Modo TV: cuántos días mira la fecha de registro del pedido, CONTANDO HOY (04-nov-2026: 7 = hoy y los 6 anteriores). */
    public const DIAS_PEDIDOS_MODO_TV = 7;

    /**
     * Interruptor de los anuncios por voz del Modo TV. Vive acá, en el
     * módulo que consume la configuración, por el mismo criterio que
     * VencimientoDocumentosService::CLAVE_SUSPENSION_AUTOMATICA: la clave
     * la define quien la usa, y Configuraciones solo la expone para la
     * pantalla de Sistemas -> el nombre de la clave no queda escrito en
     * dos lugares distintos.
     */
    public const CLAVE_ANUNCIOS_VOZ = 'anuncios_voz_modo_tv';

    // ------------------------------------------------------------------
    // Anuncios por voz del Modo TV
    // ------------------------------------------------------------------

    /**
     * ¿El Modo TV debe cantar por voz los cambios de estado?
     *
     * Por defecto ENCENDIDO: si la clave todavía no existe, se asume que
     * sí -> es lo que se pidió y evita que la función quede muda hasta que
     * alguien entre a Configuraciones a prenderla.
     *
     * El interruptor es GLOBAL (una sola fila en Configuracion), no por
     * empresa ni por pantalla: la decisión es "esta bodega usa anuncios o
     * no", y quien la toma es Sistemas desde Configuraciones.
     */
    public function anunciosVozActivos(): bool
    {
        return Configuracion::obtener(self::CLAVE_ANUNCIOS_VOZ, '1') === '1';
    }

    public function definirAnunciosVoz(bool $activo, int $idUsuario): void
    {
        Configuracion::establecer(self::CLAVE_ANUNCIOS_VOZ, $activo ? '1' : '0', $idUsuario);
    }

    // ------------------------------------------------------------------
    // Permisos
    // ------------------------------------------------------------------

    /**
     * Ver el calendario (incluye Modo TV): Sistemas, Admin, Compras y
     * Calidad (pedido explícito del usuario, 27-ago-2026). El CRUD
     * (crear/editar/eliminar horarios) es más restringido, ver
     * verificarAccesoGestion. Bodega desde el 25-nov-2026: ve el calendario
     * y los pedidos fuera de planificación (FueraPlanificacionService usa
     * esta misma puerta), sin gestionar nada.
     */
    public function verificarAccesoLectura(Usuario $usuario, int $idEmpresa): void
    {
        $tieneAcceso = $usuario->esSistemas($idEmpresa)
            || $usuario->esAdmin($idEmpresa)
            || $usuario->esCompras($idEmpresa)
            || $usuario->esCalidad($idEmpresa)
            || $usuario->esBodega($idEmpresa);

        if (! $tieneAcceso) {
            throw new AccessDeniedHttpException('No tiene permisos para ver el calendario de horarios de entrega.');
        }
    }

    /**
     * Gestión (CRUD) del calendario: Sistemas, Admin, Compras (27-ago-2026)
     * y Calidad (acceso total desde el 16-oct-2026, pedido explícito del
     * usuario).
     */
    public function verificarAccesoGestion(Usuario $usuario, int $idEmpresa): void
    {
        $tieneAcceso = $usuario->esSistemas($idEmpresa)
            || $usuario->esAdmin($idEmpresa)
            || $usuario->esCompras($idEmpresa)
            || $usuario->esCalidad($idEmpresa);

        if (! $tieneAcceso) {
            throw new AccessDeniedHttpException('Solo Sistemas, Admin, Compras o Calidad pueden gestionar el calendario de horarios de entrega.');
        }
    }

    /**
     * Este endpoint (/horarios-entrega/hoy) lo comparten 2 pantallas con
     * audiencias distintas -> acá se deja pasar la UNIÓN de las dos, y
     * cada pantalla filtra más estricto por su cuenta en el frontend
     * (RoleRoute):
     *   - Modo TV (dentro de Calendario): Sistemas, Admin, Calidad, Compras
     *     y Bodega (25-nov-2026).
     *   - Seguimiento de hoy: SOLO Sistemas y Guardia (pedido explícito
     *     del usuario, 27-ago-2026 -> Admin/Compras/Calidad ya NO entran
     *     a esta pantalla, aunque el endpoint técnicamente los deje).
     */
    public function verificarAccesoOperativo(Usuario $usuario, int $idEmpresa): void
    {
        $tieneAcceso = $usuario->esSistemas($idEmpresa)
            || $usuario->esAdmin($idEmpresa)
            || $usuario->esCompras($idEmpresa)
            || $usuario->esCalidad($idEmpresa)
            || $usuario->esGuardia($idEmpresa)
            // Cuenta de las pantallas de TV (11-nov-2026): solo lectura.
            || $usuario->esModoTv($idEmpresa)
            // Bodega (25-nov-2026): el Modo TV del calendario, solo lectura.
            // Seguimiento de hoy no le aparece (lo filtra su RoleRoute) y
            // marcar arribos sigue siendo de verificarAccesoCambiarEstado.
            || $usuario->esBodega($idEmpresa);

        if (! $tieneAcceso) {
            throw new AccessDeniedHttpException('No tiene permisos para ver el seguimiento de entregas de hoy.');
        }
    }

    /**
     * Cambios de estado (marcar arribo, solicitar aprobación): SOLO
     * Guardia, Sistemas y Calidad (pedido explícito del usuario). Admin y
     * Compras quedaron fuera -> ya no marcan nada a mano, Compras además
     * perdió "marcar entregado" porque ahora es 100% automático vía SIGH.
     */
    private function verificarAccesoCambiarEstado(Usuario $usuario, int $idEmpresa): void
    {
        $tieneAcceso = $usuario->esSistemas($idEmpresa) || $usuario->esGuardia($idEmpresa) || $usuario->esCalidad($idEmpresa);

        if (! $tieneAcceso) {
            throw new AccessDeniedHttpException('Solo Guardia, Calidad o Sistemas pueden cambiar el estado de una entrega.');
        }
    }

    /**
     * Entrar a la bandeja de aprobaciones de arribo: los aprobadores de
     * Bodega y quien tenga hoy una delegación suya (18-dic-2026, pedido del
     * usuario; antes Calidad y la persona designada, Valeria Acurio), y
     * Sistemas como respaldo. La designación es por persona, no por rol: ver
     * AprobadoresArriboService. Qué solicitudes ve cada uno lo decide su
     * clasificación (listarSolicitudesPendientes).
     */
    private function verificarAccesoResolverAprobacion(Usuario $usuario, int $idEmpresa): void
    {
        if (! $this->aprobadores()->entraALaBandeja($usuario, $idEmpresa)) {
            throw new AccessDeniedHttpException('Las aprobaciones de arribo las resuelve Bodega.');
        }
    }

    private function aprobadores(): AprobadoresArriboService
    {
        return app(AprobadoresArriboService::class);
    }

    // ------------------------------------------------------------------
    // Lectura
    // ------------------------------------------------------------------

    /**
     * Todos los horarios activos de la empresa (o de una sola
     * clasificación si se pide), con el proveedor y su código BC ya
     * resueltos, ordenados por día de la semana y hora de llegada -> es
     * el orden natural para dibujar el calendario y el Modo TV.
     */
    public function listar(Usuario $usuario, int $idEmpresa, ?string $clasificacion = null): Collection
    {
        $this->verificarAccesoLectura($usuario, $idEmpresa);

        // Solo el calendario SEMANAL: los pedidos fuera de planificación
        // tienen su propia sección (FueraPlanificacionService::semana). Esto
        // lo usa también la integración con BC: si los incluyera, BC los
        // vería como horarios que no tiene y los daría de baja.
        $query = HorarioEntregaProveedor::where('Id_Empresa', $idEmpresa)
            ->planificados()
            ->where('Activo', 1)
            ->with('proveedor');

        if ($clasificacion) {
            $query->where('Clasificacion', $clasificacion);
        }

        $horarios = $query->get();

        $codigosBc = $this->resolverCodigosBc($idEmpresa, $horarios->pluck('proveedor')->filter());

        return $horarios
            ->map(fn (HorarioEntregaProveedor $h) => $this->serializar($h, $codigosBc))
            ->sort(function ($a, $b) {
                $ordenDia = (self::ORDEN_DIAS[$a['dia_entrega']] ?? 99) <=> (self::ORDEN_DIAS[$b['dia_entrega']] ?? 99);

                return $ordenDia !== 0 ? $ordenDia : strcmp($a['hora_llegada'] ?? '', $b['hora_llegada'] ?? '');
            })
            ->values();
    }

    /**
     * Calendario de UN SOLO proveedor -> lo usa la sección de Pedidos del
     * proveedor (pedido explícito del usuario: "el calendario debe
     * mostrarle al proveedor el horario y fechas que tiene para
     * entregar"). Sin permiso de lectura interno: cualquier usuario
     * Proveedor ve solo SU PROPIO horario, nunca el de otro.
     *
     * Cada día trae además sus pedidos (27-oct-2026, pedido del usuario:
     * "que aparezcan sus números de pedido para ese día"): la próxima fecha
     * de ese día de la semana (hoy incluido, a lo sumo 6 días adelante) y
     * los pedidos abiertos del proveedor con recepción esperada esa fecha.
     */
    public function misHorarios(Usuario $usuario, int $idEmpresa): Collection
    {
        if ($usuario->Tipo_Usuario !== 'Proveedor') {
            throw new AccessDeniedHttpException('Este calendario es solo para usuarios Proveedor.');
        }

        $proveedor = $usuario->proveedores()->where('Id_Empresa', $idEmpresa)->first();

        if (! $proveedor) {
            return collect();
        }

        $hoy = now()->startOfDay();

        // El calendario semanal y, desde el 19-nov-2026, los pedidos fuera de
        // planificación del proveedor que todavía no pasaron (su turno suelto
        // de esta semana, con su fecha).
        $horarios = HorarioEntregaProveedor::where('Id_Empresa', $idEmpresa)
            ->where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->where(fn ($q) => $q->whereNull('Fecha_Fuera_Planificacion')
                ->orWhereDate('Fecha_Fuera_Planificacion', '>=', $hoy->toDateString()))
            ->with('proveedor')
            ->get();

        $codigosBc = $this->resolverCodigosBc($idEmpresa, $horarios->pluck('proveedor')->filter());

        // Próxima fecha de cada día de la semana, desde hoy.
        $proximaFecha = [];
        for ($i = 0; $i < 7; $i++) {
            $fecha = $hoy->copy()->addDays($i);
            $proximaFecha[self::DIA_POR_INDICE[$fecha->dayOfWeek]] = $fecha->toDateString();
        }

        // Una sola consulta para la semana. CONVERT explícito: la columna es
        // [date] y el driver es ambiguo con DATEFORMAT dmy (ver BaseModel).
        $pedidosPorFecha = PedidoCompra::where('Id_Empresa', $idEmpresa)
            ->where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->where('Estado', 'Abierto')
            ->whereRaw('CONVERT(date, Fecha_Recepcion_Esperada) BETWEEN CONVERT(date, ?) AND CONVERT(date, ?)', [
                $hoy->toDateString(),
                $hoy->copy()->addDays(6)->toDateString(),
            ])
            ->orderBy('Nro_Pedido')
            ->get(['Nro_Pedido', 'Fecha_Recepcion_Esperada'])
            ->groupBy(fn (PedidoCompra $p) => $p->Fecha_Recepcion_Esperada?->format('Y-m-d'));

        return $horarios
            ->map(function (HorarioEntregaProveedor $h) use ($codigosBc, $proximaFecha, $pedidosPorFecha) {
                $fecha = $h->esFueraDePlanificacion()
                    ? $h->Fecha_Fuera_Planificacion->toDateString()
                    : ($proximaFecha[$h->Dia_Entrega] ?? null);

                return [
                    ...$this->serializar($h, $codigosBc),
                    'proxima_fecha' => $fecha,
                    'pedidos' => $fecha
                        ? $pedidosPorFecha->get($fecha, collect())->pluck('Nro_Pedido')->unique()->values()->all()
                        : [],
                ];
            })
            ->sort(function ($a, $b) {
                $ordenDia = (self::ORDEN_DIAS[$a['dia_entrega']] ?? 99) <=> (self::ORDEN_DIAS[$b['dia_entrega']] ?? 99);

                return $ordenDia !== 0 ? $ordenDia : strcmp($a['hora_llegada'] ?? '', $b['hora_llegada'] ?? '');
            })
            ->values();
    }

    /**
     * Seguimiento en vivo de HOY: solo los horarios de la empresa cuyo
     * Dia_Entrega coincide con el día de hoy, con el estado ya calculado
     * y SIN los ya "Recibido" -> pedido explícito del usuario: "los que
     * son finalizados ya no deben salir". Ordenado por hora de llegada
     * ascendente (el próximo primero, como un tablero de aeropuerto).
     */
    /**
     * $incluirRecibidos lo usa SOLO el Modo TV. El resto de las pantallas
     * (Seguimiento de hoy) siguen sin ver los Recibido, como hasta ahora.
     *
     * POR QUÉ HIZO FALTA: los anuncios por voz del Modo TV se disparan
     * comparando el estado de cada fila contra el de la lectura anterior.
     * Con los Recibido filtrados, ese proveedor no cambiaba de estado: la
     * fila DESAPARECÍA, y "desapareció" no alcanza para anunciar que
     * entregó (una fila también se va al cambiar de franja horaria o al
     * recargar, y ahí se cantarían entregas que nunca pasaron). Devolviendo
     * el estado real, el cambio Arribo/En_Recepcion -> Recibido es un
     * cambio de estado normal y se anuncia como cualquier otro.
     */
    /**
     * $soloConPedidosRecientes lo usa SOLO el Modo TV (04-nov-2026, pedido del
     * usuario): un proveedor sin pedidos no tiene nada que entregar, así que no
     * se lo muestra. Entra si tiene al menos un pedido activo REGISTRADO en BC
     * en los últimos DIAS_PEDIDOS_MODO_TV días contando hoy (Fecha_Registro_BC, contado
     * desde la fecha de cada día). Seguimiento de hoy sigue mostrando a todos.
     */
    public function listarDeHoy(
        Usuario $usuario,
        int $idEmpresa,
        ?string $clasificacion = null,
        bool $incluirRecibidos = false,
        bool $soloConPedidosRecientes = false
    ): Collection {
        $this->verificarAccesoOperativo($usuario, $idEmpresa);

        $hoy = now();

        // Las citas de hoy: el calendario semanal de este día de la semana y
        // los pedidos fuera de planificación con fecha de hoy (19-nov-2026).
        $query = HorarioEntregaProveedor::where('Id_Empresa', $idEmpresa)
            ->where('Activo', 1)
            ->queTocanEl($hoy)
            ->with('proveedor');

        if ($clasificacion) {
            $query->where('Clasificacion', $clasificacion);
        }

        if ($soloConPedidosRecientes) {
            // Un turno fuera de planificación se agendó a propósito para hoy:
            // sale siempre, tenga o no pedidos recientes en la copia de BC.
            $ids = $this->idsConPedidosRecientes($idEmpresa, $hoy);
            $query->where(fn ($q) => $q->whereNotNull('Fecha_Fuera_Planificacion')->orWhereIn('Id_Proveedor', $ids));
        }

        $horarios = $query->get();

        $codigosBc = $this->resolverCodigosBc($idEmpresa, $horarios->pluck('proveedor')->filter());

        $estadosDelDia = HorarioEntregaEstadoDiario::whereIn('Id_Horario_Entrega_Proveedor', $horarios->pluck('Id_Horario_Entrega_Proveedor'))
            ->whereDate('Fecha', $hoy->toDateString())
            ->get()
            ->keyBy('Id_Horario_Entrega_Proveedor');

        // Turnos seguidos (03-dic-2026): con TODAS las citas de hoy de esos
        // proveedores, no solo las de esta clasificación, porque el turno
        // hermano puede ser de otra.
        $bloques = TurnosSeguidos::delDia($idEmpresa, $hoy, $horarios->pluck('Id_Proveedor'));
        $idsConHermanos = collect($bloques)->flatMap(fn (array $b) => $b['ids'])
            ->merge($horarios->pluck('Id_Horario_Entrega_Proveedor'))
            ->map(fn ($id) => (int) $id)->unique()->values();

        // La solicitud del bloque cuenta para todos sus turnos: así el
        // Guardia no la vuelve a pedir desde el turno hermano.
        $idsConSolicitudPendiente = $idsConHermanos->chunk(1000)
            ->flatMap(fn (Collection $tanda) => SolicitudAprobacionArribo::whereIn('Id_Horario_Entrega_Proveedor', $tanda->all())
                ->whereDate('Fecha', $hoy->toDateString())
                ->where('Estado', 'Pendiente')
                ->pluck('Id_Horario_Entrega_Proveedor'))
            ->map(fn ($id) => (int) $id)
            ->flip();

        // ¿Tiene orden de compra con entrega hoy? y en qué bodegas (04-dic-2026).
        $pedidosHoy = app(PedidosDelDiaService::class)
            ->porProveedor($idEmpresa, $horarios->pluck('proveedor')->filter()->unique('Id_Proveedor')->values(), $hoy->toDateString());

        return $horarios
            ->map(function (HorarioEntregaProveedor $h) use ($codigosBc, $estadosDelDia, $idsConSolicitudPendiente, $bloques, $hoy, $pedidosHoy) {
                $id = (int) $h->Id_Horario_Entrega_Proveedor;
                $estadoDiario = $estadosDelDia->get($id);
                $bloque = $bloques[$id] ?? TurnosSeguidos::solo($h);
                $estado = $this->calcularEstado($h, $estadoDiario, $hoy, $bloque);
                $infoPedidos = $pedidosHoy[(int) $h->Id_Proveedor] ?? null;

                // Sin orden para hoy (confirmado en BC) y sin arribo: no es un
                // atraso ni un rechazo. Un turno fuera de planificación se creó
                // para una orden concreta, así que nunca cae acá; y si el
                // proveedor igual llegó (Arribo/En_Recepcion/Recibido), manda
                // lo que pasó de verdad.
                if ($infoPedidos !== null && ! $infoPedidos['con_pedido'] && $h->Fecha_Fuera_Planificacion === null
                    && in_array($estado, [self::ESTADO_PROGRAMADO, self::ESTADO_ATRASADO, self::ESTADO_RECHAZADO], true)) {
                    $estado = self::ESTADO_SIN_PEDIDO;
                }

                return [
                    ...$this->serializar($h, $codigosBc),
                    'estado' => $estado,
                    // null = no se pudo saber (sin RUC, RUC que no está en BC o BC caído).
                    'tiene_pedido_hoy' => $infoPedidos['con_pedido'] ?? null,
                    'bodegas' => $infoPedidos['bodegas'] ?? [],
                    'pedidos_bc' => $infoPedidos['pedidos'] ?? [],
                    'hora_arribo_real' => $estadoDiario?->Hora_Arribo_Real?->format('H:i'),
                    'hora_recepcion_real' => $estadoDiario?->Hora_Recepcion_Real?->format('H:i'),
                    'hora_recibido_real' => $estadoDiario?->Hora_Entregado_Real?->format('H:i'),
                    // Salida marcada por el Guardia (22-dic-2026); null si
                    // todavía no se fue o nadie la marcó.
                    'hora_salida_real' => $estadoDiario?->Hora_Salida_Real?->format('H:i'),
                    // Pedido explícito del usuario: mostrar en la pantalla
                    // de seguimiento con qué documento de SIGH se hizo el
                    // match automático (para poder ubicarlo del lado de
                    // SIGH si hace falta revisar algo). Null hasta que
                    // llegue a En_Recepcion.
                    'nro_documento_bc' => $estadoDiario?->Nro_Documento_Bc,
                    'tiene_solicitud_pendiente' => collect($bloque['ids'])->contains(fn (int $i) => $idsConSolicitudPendiente->has($i)),
                ];
            })
            // Seguimiento de hoy (sin $incluirRecibidos): desde el 22-dic-2026
            // el proveedor sale de la lista cuando el Guardia marca su SALIDA,
            // no cuando bodega lo recibe. Un Recibido sin salida sigue a la
            // vista (el camión todavía está adentro y hay que marcarle la
            // salida); uno que ya salió no, esté o no recibido. Antes se
            // ocultaban todos los Recibido. El Modo TV pide los recibidos y
            // no cambia.
            ->filter(fn (array $fila) => $incluirRecibidos || $fila['hora_salida_real'] === null)
            // El Modo TV muestra solo a quien tiene algo que entregar: un
            // proveedor sin orden hoy no va ni a "Programados" ni a "No llegaron".
            ->filter(fn (array $fila) => ! $soloConPedidosRecientes || $fila['estado'] !== self::ESTADO_SIN_PEDIDO)
            ->sort(fn ($a, $b) => strcmp($a['hora_llegada'] ?? '', $b['hora_llegada'] ?? ''))
            ->values();
    }

    /**
     * Ids de los proveedores de la empresa con algún pedido registrado en BC
     * en los últimos DIAS_PEDIDOS_MODO_TV días CONTANDO HOY (con 7: hoy y los 6 anteriores), por
     * FECHA (CONVERT(date, ...)) para que la hora no deje afuera un pedido de
     * hoy o del primer día del rango.
     *
     * La fuente es el ESPEJO de BC (BC_Cab_Pedido_Compra, que se carga varias
     * veces al día), enganchado al proveedor del portal por RUC
     * (BC_Ficha_Proveedor.Nro_Identificacion = Proveedor.Ruc), cualquier estado.
     * La primera versión (04-nov 11:58) leía Pedido_Compra, la copia del portal,
     * que dejó de llenarse el 27-oct: el Modo TV quedó vacío. Pedido_Compra se
     * sigue sumando por si un pedido existe solo ahí.
     */
    private function idsConPedidosRecientes(int $idEmpresa, Carbon $hoy): array
    {
        $desde = $hoy->copy()->subDays(self::DIAS_PEDIDOS_MODO_TV - 1)->toDateString();
        $hasta = $hoy->toDateString();
        $entreFechas = 'CONVERT(date, %s) BETWEEN CONVERT(date, ?) AND CONVERT(date, ?)';

        $ids = PedidoCompra::where('Id_Empresa', $idEmpresa)
            ->where('Activo', 1)
            ->whereRaw(sprintf($entreFechas, 'Fecha_Registro_BC'), [$desde, $hasta])
            ->distinct()
            ->pluck('Id_Proveedor');

        $empresaBc = trim((string) Empresa::whereKey($idEmpresa)->value('Empresa_BC'));

        if ($empresaBc !== '') {
            $rucs = DB::table('BC_Cab_Pedido_Compra as c')
                ->join('BC_Ficha_Proveedor as p', function ($join) {
                    $join->on('p.Nro_Proveedor', '=', 'c.Nro_Proveedor')
                        ->on('p.Empresa', '=', 'c.Empresa');
                })
                ->where('c.Empresa', $empresaBc)
                ->whereRaw(sprintf($entreFechas, 'c.Fecha_Registro_BC'), [$desde, $hasta])
                ->selectRaw('LTRIM(RTRIM(p.Nro_Identificacion)) as ruc');

            $ids = $ids->merge(
                Proveedor::where('Id_Empresa', $idEmpresa)
                    ->whereIn(DB::raw('LTRIM(RTRIM(Ruc))'), $rucs)
                    ->pluck('Id_Proveedor')
            );
        }

        return $ids->unique()->values()->all();
    }

    /**
     * Programado -> Atrasado -> Rechazado (se calculan solos, nunca se
     * guardan) -> Arribo (Guardia marcó directo, o Calidad aprobó una
     * solicitud) -> En_Recepcion -> Recibido (estos 2 últimos los pone el
     * job de sincronización con SIGH, ver Hora_Recepcion_Real arriba).
     *
     * $bloque (03-dic-2026, ver TurnosSeguidos): con turnos seguidos,
     * Programado hasta la hora del PRIMERO (más el margen de puntualidad de
     * 10 min) y Rechazado recién cuando pasa la
     * tolerancia del ÚLTIMO; en el medio, Atrasado. Sin bloque, el turno solo
     * (inicio = último = su hora): igual que antes.
     */
    private function calcularEstado(HorarioEntregaProveedor $h, ?HorarioEntregaEstadoDiario $estadoDiario, Carbon $ahora, ?array $bloque = null): string
    {
        if ($estadoDiario?->Hora_Entregado_Real) {
            return self::ESTADO_RECIBIDO;
        }

        if ($estadoDiario?->Hora_Recepcion_Real) {
            return self::ESTADO_EN_RECEPCION;
        }

        if ($estadoDiario?->Hora_Arribo_Real) {
            return self::ESTADO_ARRIBO;
        }

        $bloque ??= TurnosSeguidos::solo($h);
        $inicioHoy = Carbon::parse($ahora->toDateString() . ' ' . $bloque['inicio']);
        $ultimoHoy = Carbon::parse($ahora->toDateString() . ' ' . $bloque['ultimo']);

        // 30 min en el calendario semanal, 10 en un turno fuera de
        // planificación (ver HorarioEntregaProveedor::excedeTolerancia),
        // contados desde el último turno del bloque. Antes de esa hora la
        // diferencia es negativa y no excede. Va PRIMERO: en un turno fuera
        // de planificación el margen (10 min completos) no puede salvar lo
        // que ya pasó su tolerancia (10 min justos).
        if ($h->excedeTolerancia($ultimoHoy->diffInSeconds($ahora, false))) {
            return self::ESTADO_RECHAZADO;
        }

        // Margen de puntualidad (03-dic-2026): dentro de los primeros 10 min
        // todavía no está atrasado (HorarioEntregaProveedor::llegaPuntual).
        return HorarioEntregaProveedor::llegaPuntual($inicioHoy->diffInSeconds($ahora, false))
            ? self::ESTADO_PROGRAMADO
            : self::ESTADO_ATRASADO;
    }

    /** Estado que muestra un turno fuera de planificación de un día que ya pasó sin arribo. */
    public const ESTADO_NO_LLEGO = 'No_Llego';

    /**
     * Estado de una cita en cualquier fecha (sección de pedidos fuera de
     * planificación): hoy, el mismo de siempre; un día que ya pasó, lo que
     * llegó a registrarse o "No llegó"; un día que viene, Programado.
     */
    public function estadoDeLaCita(HorarioEntregaProveedor $h, ?HorarioEntregaEstadoDiario $estadoDiario, Carbon $ahora): string
    {
        $fecha = $h->Fecha_Fuera_Planificacion?->toDateString() ?? $ahora->toDateString();

        if ($fecha === $ahora->toDateString()) {
            return $this->calcularEstado($h, $estadoDiario, $ahora);
        }

        if ($fecha > $ahora->toDateString()) {
            return self::ESTADO_PROGRAMADO;
        }

        return match (true) {
            (bool) $estadoDiario?->Hora_Entregado_Real => self::ESTADO_RECIBIDO,
            (bool) $estadoDiario?->Hora_Recepcion_Real => self::ESTADO_EN_RECEPCION,
            (bool) $estadoDiario?->Hora_Arribo_Real => self::ESTADO_ARRIBO,
            default => self::ESTADO_NO_LLEGO,
        };
    }

    /**
     * serializar() de varios horarios resolviendo los códigos BC una sola
     * vez (lo usa FueraPlanificacionService).
     *
     * @param  Collection<int, HorarioEntregaProveedor>  $horarios
     * @return Collection<int, array<string, mixed>>
     */
    public function serializarVarios(Collection $horarios): Collection
    {
        if ($horarios->isEmpty()) {
            return collect();
        }

        $codigosBc = $this->resolverCodigosBc((int) $horarios->first()->Id_Empresa, $horarios->pluck('proveedor')->filter());

        return $horarios->map(fn (HorarioEntregaProveedor $h) => $this->serializar($h, $codigosBc))->values();
    }

    private function serializarEstadoDiario(HorarioEntregaProveedor $horario, HorarioEntregaEstadoDiario $estadoDiario, Carbon $ahora): array
    {
        $codigosBc = $this->resolverCodigosBc($horario->Id_Empresa, collect([$horario->proveedor])->filter());

        return [
            ...$this->serializar($horario->load('proveedor'), $codigosBc),
            'estado' => $this->calcularEstado($horario, $estadoDiario, $ahora),
            'hora_arribo_real' => $estadoDiario->Hora_Arribo_Real?->format('H:i'),
            'hora_recepcion_real' => $estadoDiario->Hora_Recepcion_Real?->format('H:i'),
            'hora_recibido_real' => $estadoDiario->Hora_Entregado_Real?->format('H:i'),
            'hora_salida_real' => $estadoDiario->Hora_Salida_Real?->format('H:i'),
            'nro_documento_bc' => $estadoDiario->Nro_Documento_Bc,
        ];
    }

    /** Proveedores activos de la empresa, para el selector del CRUD. */
    public function proveedoresDisponibles(Usuario $usuario, int $idEmpresa): Collection
    {
        $this->verificarAccesoGestion($usuario, $idEmpresa);

        $proveedores = Proveedor::where('Id_Empresa', $idEmpresa)
            ->where('Activo', 1)
            ->orderBy('Razon_Social')
            ->get(['Id_Proveedor', 'Razon_Social', 'Nombre_Comercial', 'Ruc', 'Nro_Proveedor_BC']);

        $codigosBc = $this->resolverCodigosBc($idEmpresa, $proveedores);

        return $proveedores->map(fn (Proveedor $p) => [
            'id_proveedor' => $p->Id_Proveedor,
            'nombre' => $p->nombreVisible(),
            'codigo_bc' => $codigosBc[$p->Ruc] ?? null,
            // Para buscar también por RUC en el selector.
            'ruc' => $p->Ruc,
        ])->values();
    }

    /**
     * Pedidos abiertos que ese proveedor debe entregar HOY -> lo usa el
     * modal de "Seguimiento de entregas" para Admin/Compras/Calidad
     * (pedido explícito del usuario: al hacer clic en el registro, ver
     * qué pedidos debe entregar ese proveedor ese día).
     */
    public function pedidosDelDia(Usuario $usuario, int $idEmpresa, HorarioEntregaProveedor $horario): Collection
    {
        $this->verificarAccesoOperativo($usuario, $idEmpresa);
        $this->verificarPertenece($idEmpresa, $horario);

        return PedidoCompra::where('Id_Empresa', $idEmpresa)
            ->where('Id_Proveedor', $horario->Id_Proveedor)
            ->where('Activo', 1)
            ->whereDate('Fecha_Recepcion_Esperada', now()->toDateString())
            ->orderBy('Nro_Pedido')
            ->get(['Id_Pedido_Compra', 'Nro_Pedido', 'Estado', 'Estado_Pedido_BC', 'Fecha_Recepcion_Esperada'])
            ->map(fn (PedidoCompra $p) => [
                'id_pedido_compra' => $p->Id_Pedido_Compra,
                'nro_pedido' => $p->Nro_Pedido,
                'estado' => $p->Estado,
                'estado_pedido_bc' => $p->Estado_Pedido_BC,
                'fecha_recepcion_esperada' => $p->Fecha_Recepcion_Esperada?->format('Y-m-d'),
            ])
            ->values();
    }

    // ------------------------------------------------------------------
    // CRUD
    // ------------------------------------------------------------------

    /** Mensaje cuando el calendario se administra desde Business Central (ver config portal.horarios_solo_bc). */
    public const MENSAJE_SOLO_BC = 'El calendario de horarios se administra desde Business Central '
        .'(pantalla "Calendario de horarios de entrega (portal de proveedores)"). Los cambios hechos allí llegan aquí solos.';

    /**
     * Corta la edición del calendario desde la pantalla del portal cuando se
     * administra solo desde BC (10-nov-2026). Lo llaman crear/actualizar/
     * eliminar y la carga masiva de la PANTALLA (HorarioEntregaController);
     * la integración con BC escribe por CargaMasivaHorariosService sin pasar
     * por aquí.
     */
    public function verificarEdicionDesdePortal(): void
    {
        if (config('portal.horarios_solo_bc')) {
            throw new AccessDeniedHttpException(self::MENSAJE_SOLO_BC);
        }
    }

    public function crear(Usuario $usuario, int $idEmpresa, array $datos): HorarioEntregaProveedor
    {
        $this->verificarEdicionDesdePortal();
        $this->verificarAccesoGestion($usuario, $idEmpresa);
        $validados = $this->validar($idEmpresa, $datos);

        $horario = HorarioEntregaProveedor::create([
            ...$validados,
            'Id_Empresa' => $idEmpresa,
            'Activo' => true,
            'Creado_Por' => $usuario->Id_Usuario,
            'Fecha_Creacion' => now(),
        ]);

        return $horario->load('proveedor');
    }

    public function actualizar(Usuario $usuario, int $idEmpresa, HorarioEntregaProveedor $horario, array $datos): HorarioEntregaProveedor
    {
        $this->verificarEdicionDesdePortal();
        $this->verificarAccesoGestion($usuario, $idEmpresa);
        $this->verificarPertenece($idEmpresa, $horario);

        $validados = $this->validar($idEmpresa, $datos);

        $horario->update([
            ...$validados,
            'Modificado_Por' => $usuario->Id_Usuario,
            'Fecha_Modificacion' => now(),
        ]);

        return $horario->load('proveedor');
    }

    public function eliminar(Usuario $usuario, int $idEmpresa, HorarioEntregaProveedor $horario): void
    {
        $this->verificarEdicionDesdePortal();
        $this->verificarAccesoGestion($usuario, $idEmpresa);
        $this->verificarPertenece($idEmpresa, $horario);

        // Soft-delete, mismo criterio que ClaseProveedorController: nunca
        // se borra físico, por si se necesita auditar/recuperar.
        $horario->update([
            'Activo' => false,
            'Modificado_Por' => $usuario->Id_Usuario,
            'Fecha_Modificacion' => now(),
        ]);
    }

    // ------------------------------------------------------------------
    // Marcar arribo / solicitud de aprobación
    // ------------------------------------------------------------------

    /**
     * El Guardia (o Sistemas/Calidad) marca que el proveedor llegó
     * físicamente. Solo funciona si el horario está Programado o
     * Atrasado -> si ya cayó a Rechazado, hay que pasar por
     * solicitarAprobacion() en su lugar.
     */
    public function marcarArribo(Usuario $usuario, int $idEmpresa, HorarioEntregaProveedor $horario): array
    {
        $this->verificarAccesoCambiarEstado($usuario, $idEmpresa);
        $this->verificarPertenece($idEmpresa, $horario);

        $hoy = now();

        $estadoDiario = HorarioEntregaEstadoDiario::firstOrNew([
            'Id_Horario_Entrega_Proveedor' => $horario->Id_Horario_Entrega_Proveedor,
            'Fecha' => $hoy->toDateString(),
        ]);

        if ($estadoDiario->exists && $estadoDiario->Hora_Arribo_Real) {
            throw ValidationException::withMessages([
                'horario' => ['Este proveedor ya fue marcado como arribado hoy, a las ' . $estadoDiario->Hora_Arribo_Real->format('H:i') . '.'],
            ]);
        }

        $bloque = TurnosSeguidos::bloqueDe($horario, $hoy);
        $estadoActual = $this->calcularEstado($horario, $estadoDiario->exists ? $estadoDiario : null, $hoy, $bloque);

        if ($estadoActual === self::ESTADO_RECHAZADO) {
            $desde = count($bloque['ids']) > 1 ? ' después del último turno seguido, el de las ' . $bloque['ultimo'] : '';

            throw ValidationException::withMessages([
                'horario' => [$horario->esFueraDePlanificacion()
                    ? 'Este pedido fuera de planificación ya pasó los ' . $horario->toleranciaMinutos() . ' min de tolerancia: no se puede registrar el arribo.'
                    : 'Este horario ya pasó a Rechazado (más de ' . config('portal.minutos_atrasado_a_rechazado', 30) . ' min de atraso' . $desde . '). Envía una solicitud de aprobación en su lugar.'],
            ]);
        }

        // Turnos seguidos (03-dic-2026): el camión llega una vez y el arribo
        // queda en todos los turnos del bloque. Los que ya tenían arribo no
        // se tocan.
        DB::transaction(function () use ($bloque, $estadoDiario, $usuario, $hoy) {
            foreach ($bloque['ids'] as $id) {
                $estado = $id === (int) $estadoDiario->Id_Horario_Entrega_Proveedor
                    ? $estadoDiario
                    : HorarioEntregaEstadoDiario::firstOrNew(['Id_Horario_Entrega_Proveedor' => $id, 'Fecha' => $hoy->toDateString()]);

                if ($estado->exists && $estado->Hora_Arribo_Real) {
                    continue;
                }

                $estado->fill([
                    'Hora_Arribo_Real' => $hoy,
                    'Marcado_Arribo_Por' => $usuario->Id_Usuario,
                    'Fecha_Creacion' => $estado->Fecha_Creacion ?? $hoy,
                    'Fecha_Modificacion' => $hoy,
                ])->save();
            }
        });

        // Un solo aviso a Calidad por bloque, con todas sus horas.
        $this->notificarArriboACalidad($horario, $usuario, $hoy, implode(' y ', $bloque['horas']));

        return $this->serializarEstadoDiario($horario, $estadoDiario, $hoy);
    }

    /**
     * El Guardia pide aprobación para registrar un arribo que ya cayó en
     * Rechazado. Le llega por correo a quien aprueba cada clasificación del
     * bloque (o a su delegado de hoy) y queda pendiente hasta que alguno la
     * apruebe o rechace desde /calendario/aprobaciones.
     */
    public function solicitarAprobacion(Usuario $usuario, int $idEmpresa, HorarioEntregaProveedor $horario): SolicitudAprobacionArribo
    {
        $this->verificarAccesoCambiarEstado($usuario, $idEmpresa);
        $this->verificarPertenece($idEmpresa, $horario);

        // Decisión del usuario (19-nov-2026): pasados los 10 min, un pedido
        // fuera de planificación no se registra, ni con aprobación.
        if ($horario->esFueraDePlanificacion()) {
            throw ValidationException::withMessages([
                'horario' => ['Los pedidos fuera de planificación no admiten solicitud de aprobación: pasados ' . $horario->toleranciaMinutos() . ' min de atraso ya no se registra el arribo.'],
            ]);
        }

        $hoy = now();

        $estadoDiario = HorarioEntregaEstadoDiario::where('Id_Horario_Entrega_Proveedor', $horario->Id_Horario_Entrega_Proveedor)
            ->whereDate('Fecha', $hoy->toDateString())
            ->first();

        $bloque = TurnosSeguidos::bloqueDe($horario, $hoy);
        $estadoActual = $this->calcularEstado($horario, $estadoDiario, $hoy, $bloque);

        if ($estadoActual !== self::ESTADO_RECHAZADO) {
            throw ValidationException::withMessages([
                'horario' => ['Este horario todavía no está Rechazado: puedes marcar el arribo directo.'],
            ]);
        }

        // Turnos seguidos: una sola solicitud por bloque (al aprobarla, el
        // arribo queda en todos sus turnos).
        $yaTienePendiente = SolicitudAprobacionArribo::whereIn('Id_Horario_Entrega_Proveedor', $bloque['ids'])
            ->whereDate('Fecha', $hoy->toDateString())
            ->where('Estado', 'Pendiente')
            ->exists();

        if ($yaTienePendiente) {
            throw ValidationException::withMessages([
                'horario' => ['Ya existe una solicitud de aprobación pendiente para este proveedor hoy.'],
            ]);
        }

        // Las clasificaciones de TODOS los turnos del bloque deciden a quién
        // le llega (18-dic-2026): Perecibles y No perecibles juntos -> a los
        // dos aprobadores, y vale el primero que responda.
        $clasificaciones = AprobadoresArriboService::ordenar(
            HorarioEntregaProveedor::whereIn('Id_Horario_Entrega_Proveedor', $bloque['ids'])->pluck('Clasificacion')
        ) ?: [$horario->Clasificacion];

        $solicitud = SolicitudAprobacionArribo::create([
            'Id_Horario_Entrega_Proveedor' => $horario->Id_Horario_Entrega_Proveedor,
            'Fecha' => $hoy->toDateString(),
            'Solicitado_Por' => $usuario->Id_Usuario,
            'Fecha_Solicitud' => $hoy,
            'Estado' => 'Pendiente',
            'Clasificaciones' => implode(',', $clasificaciones),
        ]);

        $this->notificarSolicitudAprobacion($horario, $usuario, $solicitud, $bloque['horas'] ?? []);

        return $solicitud;
    }

    // ------------------------------------------------------------------
    // Marcar salida (22-dic-2026)
    // ------------------------------------------------------------------

    /**
     * El Guardia (o Calidad/Sistemas, los mismos que marcan el arribo) marca
     * que el proveedor se fue (22-dic-2026, pedido del usuario: "que el
     * guardia también marque la salida de los proveedores"). Hasta ese día
     * solo existía la salida PROGRAMADA del calendario.
     *
     * Reglas (diseño aprobado por el usuario el 22-dic-2026):
     *  - Solo con el arribo registrado (marcado por el Guardia o aprobado):
     *    sin llegada no hay salida. Sí puede ser antes de Recibido: bodega a
     *    veces cierra la orden en el sistema cuando el camión ya se fue.
     *  - Turnos seguidos: un camión, una salida. Queda en todos los turnos
     *    del bloque que tengan arribo, igual que el arribo.
     *  - La hora es la del momento: nadie la escribe a mano. Si se marcó
     *    mal, se deshace el mismo día (deshacerSalida) y se vuelve a marcar.
     *  - Sin avisos por correo.
     */
    public function marcarSalida(Usuario $usuario, int $idEmpresa, int $idHorario): array
    {
        $this->verificarAccesoCambiarEstado($usuario, $idEmpresa);
        $horario = HorarioEntregaProveedor::findOrFail($idHorario);
        $this->verificarPertenece($idEmpresa, $horario);

        $hoy = now();
        $estadoDiario = $this->estadoDiarioDeHoy($horario, $hoy);

        if (! $estadoDiario?->Hora_Arribo_Real) {
            throw ValidationException::withMessages([
                'horario' => ['Este proveedor todavía no tiene el arribo registrado hoy: primero se marca la llegada.'],
            ]);
        }

        if ($estadoDiario->Hora_Salida_Real) {
            throw ValidationException::withMessages([
                'horario' => ['La salida de este proveedor ya se marcó hoy, a las ' . $estadoDiario->Hora_Salida_Real->format('H:i') . '.'],
            ]);
        }

        // Un UPDATE con la condición "sin salida todavía": si dos personas
        // aprietan a la vez, la segunda no pisa la hora de la primera.
        // Texto ISO con T: SQL Server lo lee igual con DATEFORMAT dmy (ver BaseModel).
        $marcadas = HorarioEntregaEstadoDiario::whereIn('Id_Horario_Entrega_Proveedor', TurnosSeguidos::bloqueDe($horario, $hoy)['ids'])
            ->whereDate('Fecha', $hoy->toDateString())
            ->whereNotNull('Hora_Arribo_Real')
            ->whereNull('Hora_Salida_Real')
            ->update([
                'Hora_Salida_Real' => $hoy->format('Y-m-d\TH:i:s'),
                'Marcado_Salida_Por' => $usuario->Id_Usuario,
                'Fecha_Modificacion' => $hoy->format('Y-m-d\TH:i:s'),
            ]);

        $estadoDiario = $estadoDiario->fresh();

        if ($marcadas === 0) {
            throw ValidationException::withMessages([
                'horario' => ['La salida de este proveedor ya se marcó hoy' . ($estadoDiario?->Hora_Salida_Real ? ', a las ' . $estadoDiario->Hora_Salida_Real->format('H:i') : '') . '.'],
            ]);
        }

        return $this->serializarEstadoDiario($horario, $estadoDiario, $hoy);
    }

    /**
     * Deshace una salida marcada por error (22-dic-2026): solo la de HOY, en
     * todos los turnos del bloque. Después se vuelve a marcar con la hora
     * del momento. Los días pasados no se tocan: son historia.
     */
    public function deshacerSalida(Usuario $usuario, int $idEmpresa, int $idHorario): array
    {
        $this->verificarAccesoCambiarEstado($usuario, $idEmpresa);
        $horario = HorarioEntregaProveedor::findOrFail($idHorario);
        $this->verificarPertenece($idEmpresa, $horario);

        $hoy = now();
        $estadoDiario = $this->estadoDiarioDeHoy($horario, $hoy);

        if (! $estadoDiario?->Hora_Salida_Real) {
            throw ValidationException::withMessages([
                'horario' => ['Este proveedor no tiene la salida marcada hoy.'],
            ]);
        }

        $horaAnterior = $estadoDiario->Hora_Salida_Real->format('H:i:s');
        $marcadaPor = $estadoDiario->Marcado_Salida_Por;

        HorarioEntregaEstadoDiario::whereIn('Id_Horario_Entrega_Proveedor', TurnosSeguidos::bloqueDe($horario, $hoy)['ids'])
            ->whereDate('Fecha', $hoy->toDateString())
            ->whereNotNull('Hora_Salida_Real')
            ->update([
                'Hora_Salida_Real' => null,
                'Marcado_Salida_Por' => null,
                'Fecha_Modificacion' => $hoy->format('Y-m-d\TH:i:s'),
            ]);

        // La tabla no guarda quién deshizo: queda en el log por si hace falta
        // reconstruir qué pasó.
        Log::info('Salida de proveedor deshecha', [
            'id_horario_entrega_proveedor' => $horario->Id_Horario_Entrega_Proveedor,
            'hora_salida_anterior' => $horaAnterior,
            'marcada_por' => $marcadaPor,
            'deshecha_por' => $usuario->Id_Usuario,
        ]);

        return $this->serializarEstadoDiario($horario, $estadoDiario->fresh(), $hoy);
    }

    private function estadoDiarioDeHoy(HorarioEntregaProveedor $horario, Carbon $hoy): ?HorarioEntregaEstadoDiario
    {
        return HorarioEntregaEstadoDiario::where('Id_Horario_Entrega_Proveedor', $horario->Id_Horario_Entrega_Proveedor)
            ->whereDate('Fecha', $hoy->toDateString())
            ->first();
    }

    /**
     * Avisa a Calidad que el proveedor ya llegó (12-nov-2026, pedido del
     * usuario; confirmado el 13-nov: a TODOS los usuarios con rol Calidad
     * de la empresa). No a una casilla fija: el aviso es para quien esté de
     * turno para recibir, que no siempre es la misma persona.
     *
     * No corta el marcado de arribo si falla: lo importante es que el
     * estado quede registrado en pantalla -el guardia tiene al proveedor
     * esperando-, así que un problema de correo se loguea y sigue. El
     * envío en sí es encolado (ver ArriboProveedorNotification).
     */
    private function notificarArriboACalidad(HorarioEntregaProveedor $horario, Usuario $quienMarco, Carbon $horaArribo, ?string $horasCitadas = null): void
    {
        try {
            $destinatarios = $this->usuariosDeCalidad($horario->Id_Empresa);

            if ($destinatarios->isEmpty()) {
                Log::warning('Arribo sin avisar: la empresa no tiene usuarios de Calidad', [
                    'id_empresa' => $horario->Id_Empresa,
                    'id_horario_entrega_proveedor' => $horario->Id_Horario_Entrega_Proveedor,
                ]);

                return;
            }

            Notification::send($destinatarios, new ArriboProveedorNotification(
                $horario->proveedor?->nombreVisible() ?? 'Proveedor',
                $horasCitadas ?? substr((string) $horario->Hora_Llegada, 0, 5),
                $horaArribo->format('H:i'),
                $quienMarco->Nombre_Completo,
                $horario->Anden_Puerta,
            ));
        } catch (\Throwable $e) {
            Log::error('No se pudo avisar a Calidad del arribo', [
                'id_horario_entrega_proveedor' => $horario->Id_Horario_Entrega_Proveedor,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Usuarios activos con rol Calidad en esa empresa.
     *
     * Mismo criterio que AvisarRecepcionesDelDiaCommand::destinatarios(),
     * pero SIN caer a Admin/Sistemas: este aviso es operativo (hay alguien
     * esperando en la puerta) y mandárselo a todo el equipo administrativo
     * varias veces al día sería ruido.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Usuario>
     */
    private function usuariosDeCalidad(int $idEmpresa): \Illuminate\Database\Eloquent\Collection
    {
        return Usuario::where('Activo', 1)
            ->whereHas('usuarioEmpresas', function ($q) use ($idEmpresa) {
                $q->where('Id_Empresa', $idEmpresa)
                    ->where('Activo', true)
                    ->whereHas('rol', fn ($r) => $r->where('Nombre_Rol', 'Calidad'));
            })
            ->get();
    }

    /**
     * Correo a quien aprueba cada clasificación de la solicitud (o a su
     * delegado de hoy, con copia al titular), 18-dic-2026. Uno por persona:
     * al que lleva No perecibles y Fruver le llega uno solo.
     *
     * No corta la solicitud si el correo falla: ya quedó guardada y se ve en
     * la bandeja; el Guardia tiene al proveedor esperando.
     *
     * @param  list<string>  $horasCitadas  las horas del bloque de turnos seguidos
     */
    private function notificarSolicitudAprobacion(HorarioEntregaProveedor $horario, Usuario $solicitante, SolicitudAprobacionArribo $solicitud, array $horasCitadas = []): void
    {
        try {
            $clasificaciones = $solicitud->clasificaciones();
            $destinatarios = $this->aprobadores()->destinatarios($clasificaciones, (int) $horario->Id_Empresa, $solicitud->Fecha);

            if ($destinatarios === []) {
                Log::warning('Solicitud de arribo sin aprobador configurado', [
                    'id_solicitud_aprobacion_arribo' => $solicitud->Id_Solicitud_Aprobacion_Arribo,
                    'clasificaciones' => $clasificaciones,
                ]);

                return;
            }

            $urlRevision = rtrim(config('app.frontend_url'), '/') . '/calendario/aprobaciones';
            $horas = $horasCitadas !== [] ? implode(' y ', $horasCitadas) : substr((string) $horario->Hora_Llegada, 0, 5);

            foreach ($destinatarios as $destinatario) {
                $envio = Mail::to($destinatario['correo']);

                if ($destinatario['copia'] !== []) {
                    $envio->cc($destinatario['copia']);
                }

                $envio->send(new SolicitudAprobacionArriboMail(
                    $horario->proveedor?->nombreVisible() ?? 'Proveedor',
                    $horas,
                    $solicitante->Nombre_Completo,
                    $solicitud->Fecha_Solicitud->format('d/m/Y H:i'),
                    $urlRevision,
                    AprobadoresArriboService::etiquetas($clasificaciones),
                    $destinatario['en_reemplazo_de'] !== [] ? implode(' y ', $destinatario['en_reemplazo_de']) : null,
                    count($destinatarios) > 1,
                ));
            }
        } catch (\Throwable $e) {
            Log::error('No se pudo avisar la solicitud de arribo', [
                'id_solicitud_aprobacion_arribo' => $solicitud->Id_Solicitud_Aprobacion_Arribo,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Bandeja: las solicitudes de hoy por resolver que le tocan a esta
     * persona (su clasificación o la de quien le delegó; Sistemas, todas).
     */
    public function listarSolicitudesPendientes(Usuario $usuario, int $idEmpresa): Collection
    {
        return $this->solicitudesDeHoyQueVe($usuario, $idEmpresa, true);
    }

    /**
     * Las de hoy que ya resolvió alguien (18-dic-2026): así el segundo
     * aprobador de una solicitud compartida ve "ya la aprobó X" en vez de
     * quedarse buscándola.
     */
    public function listarSolicitudesResueltasHoy(Usuario $usuario, int $idEmpresa): Collection
    {
        return $this->solicitudesDeHoyQueVe($usuario, $idEmpresa, false);
    }

    private function solicitudesDeHoyQueVe(Usuario $usuario, int $idEmpresa, bool $pendientes): Collection
    {
        $this->verificarAccesoResolverAprobacion($usuario, $idEmpresa);

        $hoy = now();
        $esSistemas = $usuario->esSistemas($idEmpresa);
        $queResuelve = $this->aprobadores()->clasificacionesQueResuelve($usuario, $idEmpresa, $hoy);

        $consulta = SolicitudAprobacionArribo::whereHas(
            'horario',
            fn ($q) => $q->where('Id_Empresa', $idEmpresa)
        )
            // SOLO LAS DE HOY (12-nov-2026, pedido del usuario): una
            // solicitud de arribo pide permiso para registrar una entrega
            // que está ocurriendo AHORA. La de ayer ya no se puede
            // resolver -el camión se fue- y lo único que hacía era
            // ensuciar la bandeja. Las viejas quedan en la tabla con su
            // estado Pendiente; no se tocan.
            ->whereDate('Fecha', $hoy->toDateString())
            ->with(['horario.proveedor', 'solicitante', 'resolutor']);

        $pendientes
            ? $consulta->where('Estado', 'Pendiente')->orderBy('Fecha_Solicitud')
            : $consulta->where('Estado', '<>', 'Pendiente')->orderByDesc('Fecha_Resolucion');

        return $consulta->get()
            ->filter(fn (SolicitudAprobacionArribo $s) => $esSistemas
                || array_intersect(array_keys($queResuelve), $s->clasificaciones()) !== [])
            ->map(fn (SolicitudAprobacionArribo $s) => [
                'id_solicitud_aprobacion_arribo' => $s->Id_Solicitud_Aprobacion_Arribo,
                'id_horario_entrega_proveedor' => $s->Id_Horario_Entrega_Proveedor,
                'nombre_proveedor' => $s->horario?->proveedor?->nombreVisible(),
                'hora_llegada' => $s->horario?->Hora_Llegada,
                'fecha' => $s->Fecha->format('Y-m-d'),
                'solicitado_por' => $s->solicitante?->Nombre_Completo,
                'fecha_solicitud' => $s->Fecha_Solicitud->format('Y-m-d H:i'),
                'clasificaciones' => $s->clasificaciones(),
                'en_reemplazo_de' => AprobadoresArriboService::enReemplazoDe($queResuelve, $s),
                'estado' => $s->Estado,
                'resuelto_por' => $s->resolutor?->Nombre_Completo,
                'fecha_resolucion' => $s->Fecha_Resolucion?->format('Y-m-d H:i'),
                'comentario_resolucion' => $s->Comentario_Resolucion,
            ])
            ->values();
    }

    public function aprobarSolicitud(Usuario $usuario, int $idEmpresa, int $idSolicitud): SolicitudAprobacionArribo
    {
        $solicitud = $this->solicitudDeLaEmpresa($usuario, $idEmpresa, $idSolicitud);

        // Turnos seguidos (03-dic-2026): aprobada, el arribo queda en todos
        // los turnos del bloque, no solo en el que se pidió.
        $ids = $solicitud->horario
            ? TurnosSeguidos::bloqueDe($solicitud->horario, $solicitud->Fecha)['ids']
            : [(int) $solicitud->Id_Horario_Entrega_Proveedor];

        DB::transaction(function () use ($usuario, $solicitud, $ids) {
            // Primero se toma la solicitud: si dos aprobadores aprietan a la
            // vez, solo uno la cambia y el otro recibe "ya la aprobó X".
            $this->tomarSolicitud($solicitud, $usuario, 'Aprobada');

            foreach ($ids as $id) {
                $estadoDiario = HorarioEntregaEstadoDiario::firstOrNew([
                    'Id_Horario_Entrega_Proveedor' => $id,
                    'Fecha' => $solicitud->Fecha->toDateString(),
                ]);

                // La Hora_Arribo_Real queda en el momento en que el Guardia
                // avisó (Fecha_Solicitud), no en el momento en que se
                // aprobó -> es la hora real en que el proveedor llegó.
                $estadoDiario->fill([
                    'Hora_Arribo_Real' => $estadoDiario->Hora_Arribo_Real ?? $solicitud->Fecha_Solicitud,
                    'Marcado_Arribo_Por' => $estadoDiario->Marcado_Arribo_Por ?? $solicitud->Solicitado_Por,
                    'Fecha_Creacion' => $estadoDiario->Fecha_Creacion ?? now(),
                    'Fecha_Modificacion' => now(),
                ])->save();
            }
        });

        $resuelta = $solicitud->fresh(['horario.proveedor', 'resolutor']);
        $this->avisarResolucion($resuelta, $usuario);

        return $resuelta;
    }

    public function rechazarSolicitud(Usuario $usuario, int $idEmpresa, int $idSolicitud, ?string $motivo): SolicitudAprobacionArribo
    {
        $solicitud = $this->solicitudDeLaEmpresa($usuario, $idEmpresa, $idSolicitud);

        DB::transaction(fn () => $this->tomarSolicitud($solicitud, $usuario, 'Rechazada', $motivo));

        $resuelta = $solicitud->fresh(['horario.proveedor', 'resolutor']);
        $this->avisarResolucion($resuelta, $usuario);

        return $resuelta;
    }

    /**
     * Cambia la solicitud SOLO si sigue Pendiente (un UPDATE con la
     * condición): con dos aprobadores, vale la primera respuesta.
     */
    private function tomarSolicitud(SolicitudAprobacionArribo $solicitud, Usuario $usuario, string $estado, ?string $motivo = null): void
    {
        $cambiadas = SolicitudAprobacionArribo::whereKey($solicitud->getKey())
            ->where('Estado', 'Pendiente')
            ->update([
                'Estado' => $estado,
                'Resuelto_Por' => $usuario->Id_Usuario,
                // Texto ISO con T: SQL Server lo lee igual con DATEFORMAT dmy (ver BaseModel).
                'Fecha_Resolucion' => now()->format('Y-m-d\TH:i:s'),
                'Comentario_Resolucion' => $motivo,
            ]);

        if ($cambiadas === 0) {
            throw ValidationException::withMessages([
                'solicitud' => [$this->mensajeYaResuelta($solicitud->fresh('resolutor'))],
            ]);
        }
    }

    private function mensajeYaResuelta(?SolicitudAprobacionArribo $solicitud): string
    {
        if (! $solicitud || $solicitud->Estado === 'Pendiente') {
            return 'Esta solicitud ya fue resuelta.';
        }

        $verbo = $solicitud->Estado === 'Aprobada' ? 'aprobó' : 'rechazó';
        $quien = $solicitud->resolutor?->Nombre_Completo ?? 'otra persona';
        $hora = $solicitud->Fecha_Resolucion ? ' a las ' . $solicitud->Fecha_Resolucion->format('H:i') : '';

        return "Ya la {$verbo} {$quien}{$hora}. No tienes que hacer nada.";
    }

    /**
     * Avisa a los demás que recibieron la solicitud que ya está resuelta
     * (18-dic-2026, pedido del usuario: "y a sparrales solo decirle que ya
     * está aprobado"). Al que la resolvió no le llega nada.
     */
    private function avisarResolucion(SolicitudAprobacionArribo $solicitud, Usuario $quien): void
    {
        try {
            $destinatarios = $this->aprobadores()->destinatarios(
                $solicitud->clasificaciones(),
                (int) $solicitud->horario?->Id_Empresa,
                $solicitud->Fecha
            );

            $correos = collect($destinatarios)
                ->flatMap(fn (array $d) => [$d['correo'], ...$d['copia']])
                ->unique()
                ->reject(fn (string $correo) => $correo === AprobadoresArriboService::normalizarCorreo($quien->Email))
                ->values();

            foreach ($correos as $correo) {
                Mail::to($correo)->send(new SolicitudArriboResueltaMail(
                    $solicitud->horario?->proveedor?->nombreVisible() ?? 'Proveedor',
                    substr((string) $solicitud->horario?->Hora_Llegada, 0, 5),
                    AprobadoresArriboService::etiquetas($solicitud->clasificaciones()),
                    $solicitud->Estado === 'Aprobada',
                    $quien->Nombre_Completo,
                    $solicitud->Fecha_Resolucion?->format('H:i') ?? now()->format('H:i'),
                    $solicitud->Comentario_Resolucion,
                ));
            }
        } catch (\Throwable $e) {
            Log::error('No se pudo avisar que la solicitud de arribo ya se resolvió', [
                'id_solicitud_aprobacion_arribo' => $solicitud->Id_Solicitud_Aprobacion_Arribo,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function solicitudDeLaEmpresa(Usuario $usuario, int $idEmpresa, int $idSolicitud): SolicitudAprobacionArribo
    {
        $this->verificarAccesoResolverAprobacion($usuario, $idEmpresa);

        $solicitud = SolicitudAprobacionArribo::whereHas(
            'horario',
            fn ($q) => $q->where('Id_Empresa', $idEmpresa)
        )
            ->with(['horario', 'resolutor'])
            ->findOrFail($idSolicitud);

        if (! $this->aprobadores()->puedeResolver($usuario, $idEmpresa, $solicitud)) {
            throw new AccessDeniedHttpException('Esta solicitud es de una clasificación que no te toca aprobar.');
        }

        if ($solicitud->Estado !== 'Pendiente') {
            throw ValidationException::withMessages([
                'solicitud' => [$this->mensajeYaResuelta($solicitud)],
            ]);
        }

        return $solicitud;
    }

    // ------------------------------------------------------------------
    // Sincronización automática con SIGH (usada solo por
    // SincronizarEstadosSighCommand, sin usuario -> son eventos del
    // sistema, no de una persona).
    // ------------------------------------------------------------------

    /**
     * Entregas de HOY que el job tiene que mirar: ya arribaron y no tienen
     * una marca MANUAL de recibido (Marcado_Entregado_Por con un usuario).
     *
     * Incluye las que ya están En_Recepcion o Recibido por el job: si el
     * proveedor trae otro pedido más tarde, la entrega vuelve a "En
     * recepción" y el Recibido pasa a ser el cierre del último (decisión
     * del usuario, 12-nov-2026). Son pocas filas por día.
     */
    public function estadosParaSincronizarSigh(): Collection
    {
        return HorarioEntregaEstadoDiario::whereDate('Fecha', now()->toDateString())
            ->whereNotNull('Hora_Arribo_Real')
            ->whereNull('Marcado_Entregado_Por')
            ->with('horario.proveedor')
            ->get();
    }

    /**
     * Deja la entrega como dice SIGH/WMS (salida de
     * SincronizacionSighService::resumirEntrega). Solo escribe si algo
     * cambió, y devuelve si escribió.
     *
     * Hora_Entregado_Real puede VOLVER a NULL: si después del cierre de un
     * pedido el proveedor empieza a entregar otro, la entrega está otra vez
     * en recepción. Marcado_Entregado_Por queda NULL: lo pone el sistema,
     * no una persona.
     *
     * @param  array{documento: string, recepcion: CarbonInterface, recibido: ?CarbonInterface}  $resumen
     */
    public function aplicarRecepcionSigh(HorarioEntregaEstadoDiario $estadoDiario, array $resumen): bool
    {
        $mismo = fn (?CarbonInterface $a, ?CarbonInterface $b) => $a?->format('Y-m-d H:i:s') === $b?->format('Y-m-d H:i:s');

        if ($mismo($estadoDiario->Hora_Recepcion_Real, $resumen['recepcion'])
            && $mismo($estadoDiario->Hora_Entregado_Real, $resumen['recibido'])
            && trim((string) $estadoDiario->Nro_Documento_Bc) === $resumen['documento']) {
            return false;
        }

        $estadoDiario->forceFill([
            'Hora_Recepcion_Real' => $resumen['recepcion'],
            'Hora_Entregado_Real' => $resumen['recibido'],
            'Nro_Documento_Bc' => $resumen['documento'],
            'Marcado_Entregado_Por' => null,
            'Fecha_Modificacion' => now(),
        ])->save();

        return true;
    }

    private function verificarPertenece(int $idEmpresa, HorarioEntregaProveedor $horario): void
    {
        if ((int) $horario->Id_Empresa !== $idEmpresa) {
            throw new AccessDeniedHttpException('Ese horario no pertenece a la empresa activa.');
        }
    }

    private function validar(int $idEmpresa, array $datos): array
    {
        $validados = validator($datos, [
            'id_proveedor' => [
                'required', 'integer',
                Rule::exists('Proveedor', 'Id_Proveedor')->where('Id_Empresa', $idEmpresa),
            ],
            'clasificacion' => ['required', Rule::in(HorarioEntregaProveedor::CLASIFICACIONES)],
            'dia_entrega' => ['required', Rule::in(HorarioEntregaProveedor::DIAS)],
            'anden_puerta' => ['nullable', 'string', 'max:20'],
            'hora_llegada' => ['required', 'date_format:H:i'],
            'tiempo_preparacion_min' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'tiempo_permanencia_min' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'hora_salida' => ['nullable', 'date_format:H:i'],
        ])->validate();

        return [
            'Id_Proveedor' => $validados['id_proveedor'],
            'Clasificacion' => $validados['clasificacion'],
            'Dia_Entrega' => $validados['dia_entrega'],
            'Anden_Puerta' => $validados['anden_puerta'] ?? null,
            'Hora_Llegada' => $validados['hora_llegada'],
            'Tiempo_Preparacion_Min' => $validados['tiempo_preparacion_min'] ?? null,
            'Tiempo_Permanencia_Min' => $validados['tiempo_permanencia_min'] ?? null,
            // La hora de salida ya no se escribe (23-oct-2026): es la llegada
            // más el tiempo de permanencia. Sin permanencia, no hay salida.
            'Hora_Salida' => self::horaDeSalida($validados['hora_llegada'], $validados['tiempo_permanencia_min'] ?? null),
        ];
    }

    /** "08:00" + 30 min = "08:30". null si no hay permanencia. */
    public static function horaDeSalida(string $horaLlegada, ?int $permanenciaMin): ?string
    {
        if ($permanenciaMin === null) {
            return null;
        }

        [$h, $m] = array_map('intval', explode(':', $horaLlegada));
        $total = ($h * 60 + $m + $permanenciaMin) % (24 * 60);

        return sprintf('%02d:%02d', intdiv($total, 60), $total % 60);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Código BC de cada proveedor, por RUC.
     *
     * DE DÓNDE SALE: de BC_Ficha_Proveedor, la copia de la ficha de
     * proveedores de Business Central que llena un ETL EXTERNO (esta app
     * nunca le escribe), cruzando su Nro_Identificacion con el RUC del
     * portal. Si el ETL deja de correr, los proveedores creados en BC
     * después de su última carga no aparecen ahí (pasó: la última carga de
     * las tablas BC_Ficha_* fue el 14-sep-2026, mientras los pedidos seguían
     * al día).
     *
     * RESPALDO (21-oct-2026): el Nro_Proveedor_BC que guarda el propio
     * portal cuando aprueba a un proveedor y lo postea a BC. Ese no depende
     * del ETL. Gana BC_Ficha_Proveedor si están los dos.
     *
     * @param  Collection<int, Proveedor>  $proveedores
     * @return array<string, string> Ruc -> código BC (Nro_Proveedor)
     */
    private function resolverCodigosBc(int $idEmpresa, Collection $proveedores): array
    {
        $rucs = $proveedores->pluck('Ruc')->filter()->unique()->values();

        if ($rucs->isEmpty()) {
            return [];
        }

        $delPortal = $proveedores
            ->filter(fn ($p) => $p->Ruc && $p->Nro_Proveedor_BC)
            ->mapWithKeys(fn ($p) => [$p->Ruc => trim($p->Nro_Proveedor_BC)])
            ->all();

        $empresa = Empresa::find($idEmpresa);

        if (! $empresa || ! $empresa->Empresa_BC) {
            return $delPortal;
        }

        $deBc = DB::table('BC_Ficha_Proveedor')
            ->where('Empresa', trim($empresa->Empresa_BC))
            ->whereIn('Nro_Identificacion', $rucs)
            ->pluck('Nro_Proveedor', 'Nro_Identificacion')
            ->all();

        // + y no array_merge: los RUC son numéricos, PHP los guarda como
        // claves enteras y array_merge las renumera. Con + gana BC.
        return $deBc + $delPortal;
    }

    private function serializar(HorarioEntregaProveedor $h, array $codigosBc): array
    {
        $proveedor = $h->proveedor;

        return [
            'id_horario_entrega_proveedor' => $h->Id_Horario_Entrega_Proveedor,
            'id_proveedor' => $h->Id_Proveedor,
            'codigo_proveedor' => $proveedor ? ($codigosBc[$proveedor->Ruc] ?? null) : null,
            'nombre_proveedor' => $proveedor?->nombreVisible(),
            'clasificacion' => $h->Clasificacion,
            'dia_entrega' => $h->Dia_Entrega,
            'anden_puerta' => $h->Anden_Puerta,
            'hora_llegada' => $h->Hora_Llegada,
            'tiempo_preparacion_min' => $h->Tiempo_Preparacion_Min,
            'tiempo_permanencia_min' => $h->Tiempo_Permanencia_Min,
            'hora_salida' => $h->Hora_Salida,
            // Pedido fuera de planificación (19-nov-2026): turno de una fecha
            // concreta agendado en BC, con 10 min de tolerancia y sin
            // solicitud de aprobación.
            'fuera_planificacion' => $h->esFueraDePlanificacion(),
            'fecha_fuera_planificacion' => $h->Fecha_Fuera_Planificacion?->toDateString(),
        ];
    }
}
