<?php

namespace App\Modules\Centro_Aprobacion\Services;

use App\Modules\Auth\Models\Usuario;
use App\Modules\Documentos_Proveedor\Models\TipoDocumento;
use App\Modules\Documentos_Proveedor\Services\DocumentoProveedorService;
use App\Modules\Ficha_Productos\Models\Producto;
use App\Modules\Proveedores\Models\ClaseProveedor;
use App\Modules\Proveedores\Models\EstadoProveedor;
use App\Modules\Proveedores\Services\CalificacionProveedorService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Centro de aprobación (15-dic-2026): la bandeja única de quien califica.
 *
 * POR QUÉ EXISTE. El 15-dic había 203 de 204 proveedores sin aprobar, 150
 * con la ficha completa esperando 51 días de media y más de 600 documentos
 * sin revisar. No faltaban reglas: faltaba VER la cola. Para calificar
 * había que entrar proveedor por proveedor, sin saber cuál llevaba más
 * tiempo esperando ni a cuál le faltaba un solo documento para quedar
 * aprobado.
 *
 * QUÉ HACE. Solo LEE: arma el panorama (cuántos en cada hito, en manos de
 * quién está cada proveedor) y las tres colas (fichas, documentos y
 * productos) de todos los proveedores de la empresa, ordenadas por
 * antigüedad. No califica nada: aprobar y rechazar siguen pasando por
 * CalificacionProveedorService, con las mismas reglas y los mismos avisos
 * (ver AprobacionMasivaService).
 *
 * LAS CONDICIONES SON LAS DE SIEMPRE. "Le falta X para quedar aprobado"
 * se calcula con el mismo criterio que
 * CalificacionProveedorService::diagnosticarCondicionesAprobado (ficha
 * aprobada + toda la documentación aprobada + un producto aprobado, salvo
 * el proveedor de solo servicios). Si esa regla cambia, hay que cambiarla
 * también en clasificar(): si no, esta pantalla prometería aprobaciones que
 * después no ocurren.
 *
 * Todo se resuelve con unas pocas consultas agregadas, nunca una por
 * proveedor: la pantalla se abre con todos los proveedores a la vez.
 */
class CentroAprobacionService
{
    /** A partir de cuántos días de espera una fila se marca como urgente. */
    public const DIAS_URGENTE = 30;

    public function __construct(private LecturaAsistidaService $lecturas)
    {
    }

    /**
     * Qué puede hacer este usuario en el centro. Es el mismo reparto que ya
     * existía (CalificacionProveedorService): la ficha la califican Calidad,
     * Admin, Sistemas y también Compras; los documentos y los productos en
     * su segunda revisión, solo Calidad, Admin y Sistemas.
     *
     * @return array{fichas: bool, documentos: bool, productos: bool}
     */
    public function permisos(Usuario $usuario, int $idEmpresaActiva): array
    {
        if ($usuario->Tipo_Usuario !== 'Interno') {
            throw new AccessDeniedHttpException('El centro de aprobación es solo para el personal interno.');
        }

        $califica = $usuario->esCalidad($idEmpresaActiva)
            || $usuario->esAdmin($idEmpresaActiva)
            || $usuario->esSistemas($idEmpresaActiva);

        if (! $califica && ! $usuario->esCompras($idEmpresaActiva)) {
            throw new AccessDeniedHttpException('El centro de aprobación es para Calidad, Compras, Admin y Sistemas.');
        }

        return ['fichas' => true, 'documentos' => $califica, 'productos' => $califica];
    }

    /**
     * El panorama: los hitos del recorrido, en manos de quién está cada
     * proveedor, el ritmo de revisión y la lista de proveedores por aprobar
     * ordenada por lo cerca que está cada uno.
     */
    public function panorama(Usuario $usuario, int $idEmpresaActiva): array
    {
        $permisos = $this->permisos($usuario, $idEmpresaActiva);
        $ahora = now();

        $proveedores = DB::table('Proveedor as p')
            ->leftJoin('Confirmacion_Ficha as cf', 'cf.Id_Proveedor', '=', 'p.Id_Proveedor')
            ->where('p.Id_Empresa', $idEmpresaActiva)
            ->where('p.Activo', 1)
            ->get([
                'p.Id_Proveedor', 'p.Razon_Social', 'p.Nombre_Comercial', 'p.Ruc', 'p.Ciudad',
                'p.Id_Estado_Proveedor', 'p.Porcentaje_Completado_Ficha', 'p.Fecha_Registro_Documentacion',
                'p.Fecha_Postulacion', 'cf.Fecha_Confirmacion',
            ]);

        $fichas = $this->agregadoFichas($idEmpresaActiva);
        $documentos = $this->agregadoDocumentos($idEmpresaActiva);
        $productos = $this->agregadoProductos($idEmpresaActiva);
        $clases = $this->agregadoClases($idEmpresaActiva);
        $pedidos = $this->pedidosRecientes($idEmpresaActiva, $ahora);

        $hitos = array_fill_keys(
            ['activos', 'ficha_completa', 'ficha_aprobada', 'documentacion_enviada', 'documentacion_aprobada', 'producto_aprobado', 'aprobados'],
            0
        );
        $turnos = ['revision' => 0, 'compras' => 0, 'proveedor' => 0];
        $colas = ['fichas' => 0, 'documentos' => 0, 'documentos_sin_registrar' => 0, 'productos' => 0, 'productos_compras' => 0];
        $porAprobar = [];
        $yaAprobados = [];
        $alcanzables = 0;
        $revisionesMinimas = 0;
        $conPedidos = 0;
        $esperaMaxima = 0;

        foreach ($proveedores as $p) {
            $id = (int) $p->Id_Proveedor;
            $fila = $this->clasificar(
                $p,
                $fichas->get($id),
                $documentos->get($id),
                $productos->get($id),
                $clases->get($id),
                (int) ($pedidos->get($id)->n ?? 0),
                $ahora
            );
            $aprobado = (int) $p->Id_Estado_Proveedor === EstadoProveedor::APROBADO;

            // Hitos: el que ya está aprobado pasó por todos, aunque después
            // haya subido un documento nuevo que todavía nadie revisó.
            $hitos['activos']++;
            $hitos['ficha_completa'] += ($aprobado || $fila['pasos']['ficha'] !== 'incompleta') ? 1 : 0;
            $hitos['ficha_aprobada'] += ($aprobado || $fila['pasos']['ficha'] === 'aprobada') ? 1 : 0;
            $hitos['documentacion_enviada'] += ($aprobado || $p->Fecha_Registro_Documentacion !== null) ? 1 : 0;
            $hitos['documentacion_aprobada'] += ($aprobado || $fila['pasos']['documentos'] === 'aprobada') ? 1 : 0;
            $hitos['producto_aprobado'] += ($aprobado || in_array($fila['pasos']['productos'], ['aprobado', 'no_requiere'], true)) ? 1 : 0;
            $hitos['aprobados'] += $aprobado ? 1 : 0;

            // Las colas cuentan el trabajo de TODOS los proveedores, también
            // el de los aprobados (un documento renovado se revisa igual).
            $colas['fichas'] += $fila['pasos']['ficha'] === 'por_calificar' ? 1 : 0;
            $pendientes = $fila['conteos']['documentos_por_revisar'];
            $colas[$p->Fecha_Registro_Documentacion !== null ? 'documentos' : 'documentos_sin_registrar'] += $pendientes;
            $colas['productos'] += $fila['conteos']['productos_en_calidad'];
            $colas['productos_compras'] += $fila['conteos']['productos_en_compras'];

            // Filtro "Aprobados" de la pestaña Proveedores (28-dic-2026, pedido
            // del usuario): van aparte para no mezclarse con los por aprobar ni
            // con sus conteos. Pueden tener trabajo (un documento renovado).
            if ($aprobado) {
                $yaAprobados[] = $fila;
                continue;
            }

            // La lista de "por aprobar" es solo de aspirantes: al suspendido
            // o al rechazado no lo destraba una revisión.
            if ((int) $p->Id_Estado_Proveedor !== EstadoProveedor::ASPIRANTE) {
                continue;
            }

            $turnos[$fila['turno']]++;
            $conPedidos += $fila['pedidos_90_dias'] > 0 ? 1 : 0;
            $esperaMaxima = max($esperaMaxima, (int) ($fila['dias_espera'] ?? 0));

            if ($fila['alcanzable']) {
                $alcanzables++;
                $revisionesMinimas += $fila['revisiones_para_aprobar'];
            }

            $porAprobar[] = $fila;
        }

        usort($porAprobar, [$this, 'compararPrioridad']);
        // Aprobados: primero los que tienen algo esperando revisión (el más
        // antiguo primero), después el resto por nombre.
        usort($yaAprobados, fn (array $a, array $b) => [
            $a['dias_espera'] === null ? 1 : 0, -($a['dias_espera'] ?? 0), $a['proveedor'],
        ] <=> [
            $b['dias_espera'] === null ? 1 : 0, -($b['dias_espera'] ?? 0), $b['proveedor'],
        ]);

        return [
            'permisos' => $permisos,
            'lectura_asistida' => $this->lecturas->estado(),
            'resumen' => [
                'total' => $hitos['activos'],
                'aprobados' => $hitos['aprobados'],
                'por_aprobar' => count($porAprobar),
                // Los que pueden quedar aprobados SOLO con revisiones que ya
                // están en la cola, sin esperar nada del proveedor.
                'alcanzables' => $alcanzables,
                'revisiones_minimas' => $revisionesMinimas,
                'con_pedidos_recientes' => $conPedidos,
                'espera_maxima_dias' => $esperaMaxima,
                'turno' => $turnos,
                'hitos' => [
                    ['clave' => 'activos', 'etiqueta' => 'Proveedores en el portal', 'total' => $hitos['activos']],
                    ['clave' => 'ficha_completa', 'etiqueta' => 'Ficha completa', 'total' => $hitos['ficha_completa']],
                    ['clave' => 'ficha_aprobada', 'etiqueta' => 'Ficha aprobada', 'total' => $hitos['ficha_aprobada']],
                    ['clave' => 'documentacion_enviada', 'etiqueta' => 'Documentación enviada', 'total' => $hitos['documentacion_enviada']],
                    ['clave' => 'documentacion_aprobada', 'etiqueta' => 'Documentación aprobada', 'total' => $hitos['documentacion_aprobada']],
                    ['clave' => 'producto_aprobado', 'etiqueta' => 'Con producto aprobado', 'total' => $hitos['producto_aprobado']],
                    ['clave' => 'aprobados', 'etiqueta' => 'Proveedores aprobados', 'total' => $hitos['aprobados']],
                ],
                'colas' => $colas,
                'ritmo' => $this->ritmo($idEmpresaActiva, $ahora, $colas),
            ],
            'proveedores' => $porAprobar,
            'proveedores_ya_aprobados' => $yaAprobados,
        ];
    }

    /**
     * Cola de documentos sin calificar, el más antiguo primero.
     *
     * Por defecto solo los de proveedores que ya registraron su
     * documentación: hasta que aprietan "Registrar documentación" pueden
     * seguir cambiando los archivos, así que revisarlos antes es trabajo que
     * se puede perder. Con $incluirSinRegistrar se ven todos.
     */
    public function colaDocumentos(Usuario $usuario, int $idEmpresaActiva, bool $incluirSinRegistrar = false): array
    {
        if (! $this->permisos($usuario, $idEmpresaActiva)['documentos']) {
            throw new AccessDeniedHttpException('Los documentos los califican Calidad, Admin y Sistemas.');
        }

        $ahora = now();
        $hoy = $ahora->toDateString();

        $filas = DB::table('Documento_Proveedor as d')
            ->join('Proveedor as p', 'p.Id_Proveedor', '=', 'd.Id_Proveedor')
            ->join('Tipo_Documento as t', 't.Id_Tipo_Documento', '=', 'd.Id_Tipo_Documento')
            ->join('Archivo as a', 'a.Id_Archivo', '=', 'd.Id_Archivo')
            ->where('p.Id_Empresa', $idEmpresaActiva)
            ->where('p.Activo', 1)
            ->where('d.Activo', 1)
            ->whereNull('d.Estado_Calificacion')
            // El informativo (plan de contingencia) no se califica.
            ->whereRaw("isnull(t.Codigo_Archivo, '') <> ?", [TipoDocumento::CODIGO_PLAN_CONTINGENCIA_NINO])
            ->when(! $incluirSinRegistrar, fn ($q) => $q->whereNotNull('p.Fecha_Registro_Documentacion'))
            ->get([
                'd.Id_Documento_Proveedor', 'd.Id_Proveedor', 'd.Id_Archivo', 'd.Fecha_Caducidad',
                't.Nombre_Documento', 't.Codigo_Archivo', 't.Obligatorio', 't.Requiere_Fecha_Caducidad',
                'a.Nombre_Original', 'a.Tamano_Bytes', 'a.Fecha_Carga',
                'p.Razon_Social', 'p.Ruc', 'p.Ciudad', 'p.Id_Estado_Proveedor', 'p.Fecha_Registro_Documentacion',
            ]);

        $cuentas = $this->cuentasBancarias($filas->where('Codigo_Archivo', DocumentoProveedorService::CODIGO_CERTIFICADO_BANCARIO)
            ->pluck('Id_Proveedor')->unique()->values()->all());
        $lecturas = $this->lecturas->guardadas($filas->map(fn ($f) => [
            'id' => (int) $f->Id_Documento_Proveedor,
            'archivo' => (int) $f->Id_Archivo,
            'tipo' => (string) $f->Nombre_Documento,
            'requiere_fecha' => (bool) $f->Requiere_Fecha_Caducidad,
            'fecha_caducidad' => $f->Fecha_Caducidad ? Carbon::parse($f->Fecha_Caducidad)->toDateString() : null,
            'ruc' => $f->Ruc,
            'cuenta' => $f->Codigo_Archivo === DocumentoProveedorService::CODIGO_CERTIFICADO_BANCARIO
                ? ($cuentas[(int) $f->Id_Proveedor]['nro_cuenta'] ?? null)
                : null,
        ])->all());

        $documentos = $filas->map(function ($f) use ($ahora, $hoy, $cuentas, $lecturas) {
            $id = (int) $f->Id_Documento_Proveedor;
            $caducidad = $f->Fecha_Caducidad ? Carbon::parse($f->Fecha_Caducidad)->toDateString() : null;
            $requiereFecha = (bool) $f->Requiere_Fecha_Caducidad;

            // Mismos dos frenos que CalificacionProveedorService::calificarDocumento:
            // se muestran antes para no ofrecer un "Aprobar" que va a fallar.
            $bloqueo = null;
            if ($requiereFecha && $caducidad === null) {
                $bloqueo = 'falta_fecha';
            } elseif ($caducidad !== null && $caducidad < $hoy) {
                $bloqueo = 'vencido';
            }

            $desde = $this->enColaDesde($f->Fecha_Carga, $f->Fecha_Registro_Documentacion);

            return [
                'id_documento_proveedor' => $id,
                'id_proveedor' => (int) $f->Id_Proveedor,
                'proveedor' => $this->nombre($f->Razon_Social),
                'ruc' => $f->Ruc,
                'ciudad' => $f->Ciudad,
                'proveedor_aprobado' => (int) $f->Id_Estado_Proveedor === EstadoProveedor::APROBADO,
                'documentacion_registrada' => $f->Fecha_Registro_Documentacion !== null,
                'tipo' => $f->Nombre_Documento,
                'codigo_tipo' => $f->Codigo_Archivo,
                'obligatorio' => (bool) $f->Obligatorio,
                'nombre_original' => $f->Nombre_Original,
                'tamano_kb' => (int) round(((int) $f->Tamano_Bytes) / 1024),
                'fecha_caducidad' => $caducidad,
                'requiere_fecha_caducidad' => $requiereFecha,
                'bloqueo' => $bloqueo,
                'en_cola_desde' => $desde?->toIso8601String(),
                'dias_espera' => $desde ? (int) floor($desde->diffInDays($ahora)) : 0,
                'datos_bancarios' => $f->Codigo_Archivo === DocumentoProveedorService::CODIGO_CERTIFICADO_BANCARIO
                    ? ($cuentas[(int) $f->Id_Proveedor] ?? null)
                    : null,
                'lectura' => $lecturas[$id] ?? null,
            ];
        })->sortBy([['en_cola_desde', 'asc'], ['id_documento_proveedor', 'asc']])->values()->all();

        return ['documentos' => $documentos];
    }

    /**
     * Cola de productos que ya pasaron la primera revisión y esperan la de
     * Calidad, con sus documentos. El más antiguo primero.
     */
    public function colaProductos(Usuario $usuario, int $idEmpresaActiva): array
    {
        if (! $this->permisos($usuario, $idEmpresaActiva)['productos']) {
            throw new AccessDeniedHttpException('Los productos los califican Calidad, Admin y Sistemas.');
        }

        $ahora = now();
        $hoy = $ahora->toDateString();

        $filas = DB::table('Producto as pr')
            ->join('Proveedor as p', 'p.Id_Proveedor', '=', 'pr.Id_Proveedor')
            ->leftJoin('Unidad_Presentacion as u', 'u.Id_Unidad_Presentacion', '=', 'pr.Id_Unidad_Presentacion')
            ->where('p.Id_Empresa', $idEmpresaActiva)
            ->where('p.Activo', 1)
            ->where('pr.Activo', 1)
            ->where('pr.Estado_Calificacion', 'Pendiente')
            ->where('pr.Etapa_Aprobacion', Producto::ETAPA_CALIDAD)
            ->get([
                'pr.Id_Producto', 'pr.Id_Proveedor', 'pr.Nombre_Producto', 'pr.Codigo_Barras', 'pr.Precio',
                'pr.Clasificacion', 'pr.Fecha_Modificacion', 'pr.Fecha_Creacion', 'u.Nombre_Unidad',
                'p.Razon_Social', 'p.Ruc', 'p.Fecha_Registro_Calificacion_Productos',
            ]);

        // whereIntegerInRaw: sin parámetros, así que no choca con el tope de
        // 2100 de SQL Server cuando la cola crezca (ver la bitácora del 12-nov).
        $documentos = $filas->isEmpty() ? collect() : DB::table('Documento_Producto as dp')
            ->join('Tipo_Documento_Producto as t', 't.Id_Tipo_Documento_Producto', '=', 'dp.Id_Tipo_Documento_Producto')
            ->join('Archivo as a', 'a.Id_Archivo', '=', 'dp.Id_Archivo')
            ->where('dp.Activo', 1)
            ->whereIntegerInRaw('dp.Id_Producto', $filas->pluck('Id_Producto')->all())
            ->orderBy('t.Id_Tipo_Documento_Producto')
            ->get([
                'dp.Id_Documento_Producto', 'dp.Id_Producto', 'dp.Fecha_Caducidad',
                't.Nombre_Documento', 't.Requiere_Fecha_Caducidad', 'a.Nombre_Original',
            ])
            ->groupBy('Id_Producto');

        $productos = $filas->map(function ($f) use ($ahora, $hoy, $documentos) {
            $docs = ($documentos->get($f->Id_Producto) ?? collect())->map(function ($d) use ($hoy) {
                $caducidad = $d->Fecha_Caducidad ? Carbon::parse($d->Fecha_Caducidad)->toDateString() : null;

                return [
                    'id_documento_producto' => (int) $d->Id_Documento_Producto,
                    'nombre_documento' => $d->Nombre_Documento,
                    'nombre_original' => $d->Nombre_Original,
                    'fecha_caducidad' => $caducidad,
                    'requiere_fecha_caducidad' => (bool) $d->Requiere_Fecha_Caducidad,
                    'vencido' => $caducidad !== null && $caducidad < $hoy,
                ];
            })->values();

            // Mismos frenos que CalificacionProveedorService::calificarProducto.
            $bloqueo = null;
            if ($f->Fecha_Registro_Calificacion_Productos !== null) {
                $bloqueo = 'calificacion_registrada';
            } elseif ($docs->contains(fn ($d) => $d['requiere_fecha_caducidad'] && $d['fecha_caducidad'] === null)) {
                $bloqueo = 'falta_fecha';
            }

            $desde = $f->Fecha_Modificacion ?? $f->Fecha_Creacion;
            $desde = $desde ? Carbon::parse($desde) : null;

            return [
                'id_producto' => (int) $f->Id_Producto,
                'id_proveedor' => (int) $f->Id_Proveedor,
                'proveedor' => $this->nombre($f->Razon_Social),
                'ruc' => $f->Ruc,
                'nombre_producto' => $f->Nombre_Producto,
                'clasificacion' => $f->Clasificacion,
                'codigo_barras' => $f->Codigo_Barras,
                'unidad_presentacion' => $f->Nombre_Unidad,
                'precio' => $f->Precio !== null ? (float) $f->Precio : null,
                'bloqueo' => $bloqueo,
                'en_cola_desde' => $desde?->toIso8601String(),
                'dias_espera' => $desde ? (int) floor($desde->diffInDays($ahora)) : 0,
                'documentos' => $docs->all(),
            ];
        })->sortBy([['en_cola_desde', 'asc'], ['id_producto', 'asc']])->values()->all();

        return ['productos' => $productos];
    }

    /**
     * Cola de fichas completas que nadie calificó todavía. La más antigua
     * primero, contando desde el día en que el proveedor la envió a revisión.
     */
    public function colaFichas(Usuario $usuario, int $idEmpresaActiva): array
    {
        $this->permisos($usuario, $idEmpresaActiva);

        $ahora = now();
        $agregado = $this->agregadoFichas($idEmpresaActiva);

        $fichas = DB::table('Proveedor as p')
            ->leftJoin('Confirmacion_Ficha as cf', 'cf.Id_Proveedor', '=', 'p.Id_Proveedor')
            ->where('p.Id_Empresa', $idEmpresaActiva)
            ->where('p.Activo', 1)
            ->where('p.Porcentaje_Completado_Ficha', '>=', 100)
            ->get([
                'p.Id_Proveedor', 'p.Razon_Social', 'p.Nombre_Comercial', 'p.Ruc', 'p.Ciudad', 'p.Email',
                'p.Id_Estado_Proveedor', 'p.Fecha_Postulacion', 'cf.Fecha_Confirmacion',
            ])
            ->filter(fn ($p) => $this->estadoFicha(100, $agregado->get((int) $p->Id_Proveedor)) === 'por_calificar')
            ->map(function ($p) use ($ahora) {
                $desde = $p->Fecha_Confirmacion ?? $p->Fecha_Postulacion;
                $desde = $desde ? Carbon::parse($desde) : null;

                return [
                    'id_proveedor' => (int) $p->Id_Proveedor,
                    'proveedor' => $this->nombre($p->Razon_Social),
                    'nombre_comercial' => $p->Nombre_Comercial,
                    'ruc' => $p->Ruc,
                    'ciudad' => $p->Ciudad,
                    'correo' => $p->Email,
                    'proveedor_aprobado' => (int) $p->Id_Estado_Proveedor === EstadoProveedor::APROBADO,
                    'en_cola_desde' => $desde?->toIso8601String(),
                    'dias_espera' => $desde ? (int) floor($desde->diffInDays($ahora)) : 0,
                ];
            })
            ->sortBy([['en_cola_desde', 'asc'], ['id_proveedor', 'asc']])
            ->values()
            ->all();

        return ['fichas' => $fichas];
    }

    // ------------------------------------------------------------------
    // Clasificación de un proveedor
    // ------------------------------------------------------------------

    /**
     * En qué punto está cada parte de un proveedor y qué le falta para
     * quedar aprobado. Mismo criterio que
     * CalificacionProveedorService::diagnosticarCondicionesAprobado.
     */
    private function clasificar(
        object $p,
        ?object $ficha,
        ?object $documentos,
        ?object $productos,
        ?object $clases,
        int $pedidos90,
        CarbonInterface $ahora
    ): array {
        $porcentaje = (int) $p->Porcentaje_Completado_Ficha;
        $registroDocumentacion = $p->Fecha_Registro_Documentacion;

        $calificables = (int) ($documentos->calificables ?? 0);
        $porRevisar = (int) ($documentos->por_revisar ?? 0);
        $rechazados = (int) ($documentos->rechazados ?? 0);
        $noAprobados = (int) ($documentos->no_aprobados ?? 0);

        $enCalidad = (int) ($productos->en_calidad ?? 0);
        $enCompras = (int) ($productos->en_compras ?? 0);
        $productosTotal = (int) ($productos->total ?? 0);

        $pasoFicha = $this->estadoFicha($porcentaje, $ficha);

        // Sin registrar no cuenta como aprobada aunque lo cargado esté todo
        // aprobado (28-dic-2026): la aprobación exige ahora todos los
        // obligatorios, y registrar es justo el paso que los exige. Así el
        // Centro no promete aprobar a quien todavía no los subió.
        $pasoDocumentos = match (true) {
            $rechazados > 0 => 'rechazada',
            $registroDocumentacion === null => $calificables > 0 ? 'sin_registrar' : 'vacia',
            $calificables > 0 && $noAprobados === 0 => 'aprobada',
            $porRevisar > 0 => 'por_calificar',
            default => 'vacia',
        };

        // Solo servicios: todas sus clases son "Servicio" (sin clases no
        // cuenta, igual que CalificacionProveedorService::esSoloServicios).
        $soloServicios = $clases !== null && (int) $clases->total > 0 && (int) $clases->servicio === (int) $clases->total;

        $pasoProductos = match (true) {
            $soloServicios => 'no_requiere',
            (int) ($productos->aprobados ?? 0) > 0 => 'aprobado',
            $enCalidad > 0 => 'en_calidad',
            $enCompras > 0 => 'en_compras',
            (int) ($productos->rechazados ?? 0) > 0 => 'rechazados',
            $productosTotal > 0 => 'sin_enviar',
            default => 'ninguno',
        };

        // Alcanzable: todo lo que le falta está en la cola de revisión. No
        // depende de que el proveedor haga nada más.
        $alcanzable = in_array($pasoFicha, ['aprobada', 'por_calificar'], true)
            && in_array($pasoDocumentos, ['aprobada', 'por_calificar'], true)
            && in_array($pasoProductos, ['no_requiere', 'aprobado', 'en_calidad'], true);

        $revisiones = ($pasoFicha === 'por_calificar' ? 1 : 0)
            + ($pasoDocumentos === 'por_calificar' ? $porRevisar : 0)
            // Con un producto aprobado alcanza: no hace falta calificarlos todos.
            + ($pasoProductos === 'en_calidad' ? 1 : 0);

        $faltaRevision = [];
        if ($pasoFicha === 'por_calificar') {
            $faltaRevision[] = 'Calificar la ficha';
        }
        if ($porRevisar > 0 && $registroDocumentacion !== null) {
            $faltaRevision[] = $porRevisar === 1 ? 'Revisar 1 documento' : "Revisar {$porRevisar} documentos";
        }
        if ($enCalidad > 0 && $pasoProductos !== 'aprobado') {
            $faltaRevision[] = $enCalidad === 1
                ? 'Aprobar su producto (1 en espera)'
                : "Aprobar al menos un producto ({$enCalidad} en espera)";
        }
        if ($pasoProductos === 'en_compras') {
            $faltaRevision[] = $enCompras === 1
                ? 'Primera revisión de 1 producto'
                : "Primera revisión de {$enCompras} productos";
        }

        $faltaProveedor = [];
        if ($pasoFicha === 'incompleta') {
            $faltaProveedor[] = "Completar la ficha (va en {$porcentaje} %)";
        } elseif ($pasoFicha === 'rechazada') {
            $faltaProveedor[] = 'Corregir la ficha';
        }
        if ($pasoDocumentos === 'rechazada') {
            $faltaProveedor[] = $rechazados === 1 ? 'Corregir 1 documento rechazado' : "Corregir {$rechazados} documentos rechazados";
        } elseif ($pasoDocumentos === 'sin_registrar') {
            $faltaProveedor[] = 'Registrar la documentación que ya cargó';
        } elseif ($pasoDocumentos === 'vacia') {
            $faltaProveedor[] = 'Cargar la documentación';
        }
        if ($pasoProductos === 'rechazados') {
            $faltaProveedor[] = 'Corregir los productos devueltos';
        } elseif ($pasoProductos === 'sin_enviar') {
            $faltaProveedor[] = 'Enviar sus productos a revisión';
        } elseif ($pasoProductos === 'ninguno') {
            $faltaProveedor[] = 'Registrar al menos un producto';
        }

        // En manos de quién está: si falta algo del proveedor, es suyo aunque
        // también haya revisiones pendientes (esas solas no lo aprueban).
        $turno = match (true) {
            $alcanzable => 'revision',
            $faltaProveedor !== [] => 'proveedor',
            default => 'compras',
        };

        // Desde cuándo espera algo NUESTRO: lo más viejo que tiene en la cola.
        $esperas = [];
        if ($pasoFicha === 'por_calificar') {
            $esperas[] = $p->Fecha_Confirmacion ?? $p->Fecha_Postulacion;
        }
        if ($porRevisar > 0 && $registroDocumentacion !== null) {
            $esperas[] = $this->enColaDesde($documentos->mas_antiguo ?? null, $registroDocumentacion)?->toDateTimeString();
        }
        if ($enCalidad > 0) {
            $esperas[] = $productos->calidad_desde ?? null;
        }
        if ($enCompras > 0) {
            $esperas[] = $productos->compras_desde ?? null;
        }
        $esperas = array_values(array_filter($esperas));
        $desde = $esperas !== [] ? Carbon::parse(min(array_map(fn ($f) => Carbon::parse($f)->toDateTimeString(), $esperas))) : null;

        return [
            'id_proveedor' => (int) $p->Id_Proveedor,
            'proveedor' => $this->nombre($p->Razon_Social),
            'nombre_comercial' => $p->Nombre_Comercial,
            'ruc' => $p->Ruc,
            'ciudad' => $p->Ciudad,
            'pasos' => ['ficha' => $pasoFicha, 'documentos' => $pasoDocumentos, 'productos' => $pasoProductos],
            'conteos' => [
                'porcentaje_ficha' => $porcentaje,
                'documentos_total' => $calificables,
                'documentos_por_revisar' => $porRevisar,
                'documentos_rechazados' => $rechazados,
                'productos_en_calidad' => $enCalidad,
                'productos_en_compras' => $enCompras,
            ],
            'alcanzable' => $alcanzable,
            'revisiones_para_aprobar' => $alcanzable ? $revisiones : null,
            'turno' => $turno,
            'falta_revision' => $faltaRevision,
            'falta_proveedor' => $faltaProveedor,
            'en_espera_desde' => $desde?->toIso8601String(),
            'dias_espera' => $desde ? (int) floor($desde->diffInDays($ahora)) : null,
            // Ya nos vende: tiene pedidos recientes aunque siga como aspirante.
            'pedidos_90_dias' => $pedidos90,
        ];
    }

    /**
     * Estado de la ficha con el criterio de Proveedor::estadoGeneralCalificacionFicha:
     * un campo rechazado la rechaza; aprobada solo con TODOS los campos
     * calificables aprobados.
     */
    private function estadoFicha(int $porcentaje, ?object $ficha): string
    {
        $totalCampos = count(CalificacionProveedorService::CAMPOS_SECCION1) + 2;

        if ($ficha !== null && (int) $ficha->rechazados > 0) {
            return 'rechazada';
        }

        if ($ficha !== null && (int) $ficha->total >= $totalCampos && (int) $ficha->aprobados === (int) $ficha->total) {
            return 'aprobada';
        }

        return $porcentaje >= 100 ? 'por_calificar' : 'incompleta';
    }

    /**
     * Orden de la lista: primero los que se pueden aprobar hoy, y entre ellos
     * el que menos revisiones necesita; después los que esperan a Compras y
     * al final los que dependen del proveedor. A igualdad, el que ya nos
     * vende y el que más tiempo lleva esperando.
     */
    private function compararPrioridad(array $a, array $b): int
    {
        $orden = ['revision' => 0, 'compras' => 1, 'proveedor' => 2];

        $clave = fn (array $f): array => [
            $orden[$f['turno']],
            $f['revisiones_para_aprobar'] ?? PHP_INT_MAX,
            $f['pedidos_90_dias'] > 0 ? 0 : 1,
            -($f['dias_espera'] ?? -1),
            $f['id_proveedor'],
        ];

        return $clave($a) <=> $clave($b);
    }

    // ------------------------------------------------------------------
    // Consultas agregadas (una fila por proveedor)
    // ------------------------------------------------------------------

    private function agregadoFichas(int $idEmpresa): Collection
    {
        return DB::table('Calificacion_Campo_Ficha as f')
            ->join('Proveedor as p', 'p.Id_Proveedor', '=', 'f.Id_Proveedor')
            ->where('p.Id_Empresa', $idEmpresa)
            ->where('p.Activo', 1)
            ->groupBy('f.Id_Proveedor')
            ->selectRaw("f.Id_Proveedor, count(*) as total,
                sum(case when f.Estado = 'Rechazado' then 1 else 0 end) as rechazados,
                sum(case when f.Estado = 'Aprobado' then 1 else 0 end) as aprobados")
            ->get()
            ->keyBy(fn ($f) => (int) $f->Id_Proveedor);
    }

    private function agregadoDocumentos(int $idEmpresa): Collection
    {
        $informativo = TipoDocumento::CODIGO_PLAN_CONTINGENCIA_NINO;

        return DB::table('Documento_Proveedor as d')
            ->join('Proveedor as p', 'p.Id_Proveedor', '=', 'd.Id_Proveedor')
            ->join('Tipo_Documento as t', 't.Id_Tipo_Documento', '=', 'd.Id_Tipo_Documento')
            ->join('Archivo as a', 'a.Id_Archivo', '=', 'd.Id_Archivo')
            ->where('p.Id_Empresa', $idEmpresa)
            ->where('p.Activo', 1)
            ->where('d.Activo', 1)
            ->groupBy('d.Id_Proveedor')
            ->selectRaw("d.Id_Proveedor,
                sum(case when isnull(t.Codigo_Archivo, '') <> ? then 1 else 0 end) as calificables,
                sum(case when d.Estado_Calificacion is null and isnull(t.Codigo_Archivo, '') <> ? then 1 else 0 end) as por_revisar,
                sum(case when d.Estado_Calificacion = 'Rechazado' then 1 else 0 end) as rechazados,
                sum(case when d.Estado_Calificacion is null or d.Estado_Calificacion = 'Rechazado' then 1 else 0 end) as no_aprobados,
                min(case when d.Estado_Calificacion is null and isnull(t.Codigo_Archivo, '') <> ? then a.Fecha_Carga end) as mas_antiguo",
                [$informativo, $informativo, $informativo])
            ->get()
            ->keyBy(fn ($f) => (int) $f->Id_Proveedor);
    }

    private function agregadoProductos(int $idEmpresa): Collection
    {
        $compras = Producto::ETAPA_COMPRAS;
        $calidad = Producto::ETAPA_CALIDAD;

        return DB::table('Producto as pr')
            ->join('Proveedor as p', 'p.Id_Proveedor', '=', 'pr.Id_Proveedor')
            ->where('p.Id_Empresa', $idEmpresa)
            ->where('p.Activo', 1)
            ->where('pr.Activo', 1)
            ->groupBy('pr.Id_Proveedor')
            ->selectRaw("pr.Id_Proveedor, count(*) as total,
                sum(case when pr.Estado_Calificacion = 'Aprobado' then 1 else 0 end) as aprobados,
                sum(case when pr.Estado_Calificacion = 'Rechazado' then 1 else 0 end) as rechazados,
                sum(case when pr.Estado_Calificacion = 'Pendiente' and pr.Etapa_Aprobacion = ? then 1 else 0 end) as en_compras,
                sum(case when pr.Estado_Calificacion = 'Pendiente' and pr.Etapa_Aprobacion = ? then 1 else 0 end) as en_calidad,
                min(case when pr.Estado_Calificacion = 'Pendiente' and pr.Etapa_Aprobacion = ? then isnull(pr.Fecha_Modificacion, pr.Fecha_Creacion) end) as compras_desde,
                min(case when pr.Estado_Calificacion = 'Pendiente' and pr.Etapa_Aprobacion = ? then isnull(pr.Fecha_Modificacion, pr.Fecha_Creacion) end) as calidad_desde",
                [$compras, $calidad, $compras, $calidad])
            ->get()
            ->keyBy(fn ($f) => (int) $f->Id_Proveedor);
    }

    private function agregadoClases(int $idEmpresa): Collection
    {
        return DB::table('Proveedor_Clase as pc')
            ->join('Clase_Proveedor as c', 'c.Id_Clase_Proveedor', '=', 'pc.Id_Clase_Proveedor')
            ->join('Proveedor as p', 'p.Id_Proveedor', '=', 'pc.Id_Proveedor')
            ->where('p.Id_Empresa', $idEmpresa)
            ->where('p.Activo', 1)
            ->groupBy('pc.Id_Proveedor')
            ->selectRaw('pc.Id_Proveedor, count(*) as total, sum(case when c.Nombre_Clase = ? then 1 else 0 end) as servicio', [ClaseProveedor::SERVICIO])
            ->get()
            ->keyBy(fn ($f) => (int) $f->Id_Proveedor);
    }

    private function pedidosRecientes(int $idEmpresa, CarbonInterface $ahora): Collection
    {
        return DB::table('Pedido_Compra')
            ->where('Id_Empresa', $idEmpresa)
            ->where('Activo', 1)
            ->where('Fecha_Registro_BC', '>=', $ahora->copy()->subDays(90)->toDateString())
            ->groupBy('Id_Proveedor')
            ->selectRaw('Id_Proveedor, count(*) as n')
            ->get()
            ->keyBy(fn ($f) => (int) $f->Id_Proveedor);
    }

    /**
     * Cuánto se revisó en los últimos 7 y 30 días y, a ese ritmo, cuántos
     * días tomaría vaciar la cola de hoy. Es el número que explica por qué
     * la cola no baja.
     *
     * @return array{revisiones_7_dias: int, revisiones_30_dias: int, en_cola: int, dias_para_vaciar: int|null}
     */
    private function ritmo(int $idEmpresa, CarbonInterface $ahora, array $colas): array
    {
        // Formato ISO explícito: el driver sqlsrv es ambiguo con DATEFORMAT dmy.
        $desde30 = $ahora->copy()->subDays(30)->format('Y-m-d\TH:i:s');
        $desde7 = $ahora->copy()->subDays(7)->format('Y-m-d\TH:i:s');

        $contar = function (string $tabla, string $alias, string $columna, bool $distintos = false) use ($idEmpresa, $desde30, $desde7) {
            $que = $distintos ? 'distinct ' : '';

            return DB::table("{$tabla} as {$alias}")
                ->join('Proveedor as p', 'p.Id_Proveedor', '=', "{$alias}.Id_Proveedor")
                ->where('p.Id_Empresa', $idEmpresa)
                ->where("{$alias}.Fecha_Calificacion", '>=', $desde30)
                ->selectRaw(
                    "count({$que}{$columna}) as n30, count({$que}case when {$alias}.Fecha_Calificacion >= ? then {$columna} end) as n7",
                    [$desde7]
                )
                ->first();
        };

        $documentos = $contar('Documento_Proveedor', 'd', 'd.Id_Documento_Proveedor');
        $productos = $contar('Producto', 'pr', 'pr.Id_Producto');
        // La ficha son 23 filas por proveedor: cuenta como UNA revisión.
        $fichas = $contar('Calificacion_Campo_Ficha', 'f', 'f.Id_Proveedor', distintos: true);

        $n30 = (int) $documentos->n30 + (int) $productos->n30 + (int) $fichas->n30;
        $n7 = (int) $documentos->n7 + (int) $productos->n7 + (int) $fichas->n7;
        $enCola = $colas['fichas'] + $colas['documentos'] + $colas['productos'];

        return [
            'revisiones_7_dias' => $n7,
            'revisiones_30_dias' => $n30,
            'en_cola' => $enCola,
            'dias_para_vaciar' => $n30 > 0 ? (int) ceil($enCola / ($n30 / 30)) : null,
        ];
    }

    /**
     * Cuenta bancaria que declaró cada proveedor, para contrastarla con el
     * certificado bancario antes de aprobarlo.
     *
     * @param  array<int, int>  $idsProveedor
     * @return array<int, array{banco: string|null, tipo_cuenta: string|null, nro_cuenta: string|null}>
     */
    private function cuentasBancarias(array $idsProveedor): array
    {
        if ($idsProveedor === []) {
            return [];
        }

        return DB::table('Proveedor_Cuenta_Bancaria as c')
            ->leftJoin('Banco as b', 'b.Id_Banco', '=', 'c.Id_Banco')
            ->whereIntegerInRaw('c.Id_Proveedor', $idsProveedor)
            ->get(['c.Id_Proveedor', 'b.Nombre_Banco', 'c.Tipo_Cuenta', 'c.Nro_Cuenta'])
            ->mapWithKeys(fn ($c) => [(int) $c->Id_Proveedor => [
                'banco' => $c->Nombre_Banco,
                'tipo_cuenta' => $c->Tipo_Cuenta,
                'nro_cuenta' => $c->Nro_Cuenta,
            ]])
            ->all();
    }

    /**
     * Un documento entra a la cola cuando ya está cargado Y el proveedor
     * registró su documentación: lo que ocurra último. Se usa la fecha de
     * carga del archivo y no la de modificación del documento, porque esa
     * cambia cuando quien revisa le completa la fecha de caducidad.
     */
    private function enColaDesde(mixed $fechaCarga, mixed $registroDocumentacion): ?Carbon
    {
        $fechas = array_values(array_filter([$fechaCarga, $registroDocumentacion]));

        if ($fechas === []) {
            return null;
        }

        return collect($fechas)->map(fn ($f) => Carbon::parse($f))->max();
    }

    private function nombre(?string $razonSocial): string
    {
        $nombre = trim((string) $razonSocial);

        return $nombre !== '' ? $nombre : 'Proveedor sin ficha completada';
    }
}
