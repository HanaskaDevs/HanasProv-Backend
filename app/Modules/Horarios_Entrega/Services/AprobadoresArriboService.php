<?php

namespace App\Modules\Horarios_Entrega\Services;

use App\Modules\Auth\Models\Usuario;
use App\Modules\Configuraciones\Models\Configuracion;
use App\Modules\Horarios_Entrega\Models\DelegacionAprobacionArribo;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaProveedor;
use App\Modules\Horarios_Entrega\Models\SolicitudAprobacionArribo;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Quién aprueba los arribos tardíos (18-dic-2026, pedido del usuario).
 *
 * Antes los resolvía una sola persona (Valeria Acurio) y Calidad. Ahora es
 * Bodega, según la clasificación del turno: Perecibles un jefe de
 * operaciones, No perecibles y Fruver otro. Si el camión trae turnos de
 * varias clasificaciones (turnos seguidos, una sola solicitud), les llega a
 * todos los que correspondan y vale la primera respuesta: el que llega
 * segundo ve "ya la aprobó X".
 *
 * Cada aprobador (el "titular") puede delegar sus aprobaciones entre dos
 * fechas a un supervisor o al otro aprobador, por ejemplo su día libre: ese
 * día los correos le llegan al delegado (con copia al titular) y el delegado
 * puede resolver. El titular sigue pudiendo.
 *
 * La designación es por PERSONA (su correo), no por rol, igual que antes:
 * así el día que cambie la persona se cambia el correo en
 * "Aprobaciones de arribo -> Quién aprueba" (Sistemas) y se mueven juntos el
 * aviso, el menú y el permiso. Sistemas resuelve cualquiera, como respaldo.
 */
class AprobadoresArriboService
{
    /** Clave de Configuracion de cada clasificación. */
    private const CLAVES_APROBADOR = [
        HorarioEntregaProveedor::PERECIBLES => 'arribo_aprobador_perecibles',
        HorarioEntregaProveedor::NO_PERECIBLES => 'arribo_aprobador_no_perecibles',
        HorarioEntregaProveedor::FRUVER => 'arribo_aprobador_fruver',
    ];

    public const CLAVE_SUPERVISORES = 'arribo_supervisores';

    /** Configuracion.Valor es VARCHAR(500): la lista de supervisores tiene que caber. */
    private const LARGO_MAXIMO_SUPERVISORES = 500;

    public const ETIQUETAS = [
        HorarioEntregaProveedor::PERECIBLES => 'Perecibles',
        HorarioEntregaProveedor::NO_PERECIBLES => 'No perecibles',
        HorarioEntregaProveedor::FRUVER => 'Fruver',
    ];

    /** @var array<string, string>|null */
    private ?array $aprobadoresLeidos = null;

    // ------------------------------------------------------------------
    // Quién es quién
    // ------------------------------------------------------------------

    public static function normalizarCorreo(?string $correo): string
    {
        return strtolower(trim((string) $correo));
    }

    /** Correos separados por coma, punto y coma, espacios o saltos de línea. */
    public static function listaDeCorreos(?string $texto): array
    {
        return collect(preg_split('/[\s,;]+/', (string) $texto) ?: [])
            ->map(fn ($c) => self::normalizarCorreo($c))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** "Perecibles y No perecibles", en el orden del calendario. */
    public static function etiquetas(array $clasificaciones): string
    {
        $nombres = collect(HorarioEntregaProveedor::CLASIFICACIONES)
            ->filter(fn ($c) => in_array($c, $clasificaciones, true))
            ->map(fn ($c) => self::ETIQUETAS[$c])
            ->values();

        return $nombres->count() > 1
            ? $nombres->slice(0, -1)->implode(', ') . ' y ' . $nombres->last()
            : (string) $nombres->first();
    }

    /** Ordena y deja sin repetir, en el orden del calendario. */
    public static function ordenar(iterable $clasificaciones): array
    {
        $lista = collect($clasificaciones)->all();

        return array_values(array_filter(
            HorarioEntregaProveedor::CLASIFICACIONES,
            fn ($c) => in_array($c, $lista, true)
        ));
    }

    /**
     * Correo del aprobador de cada clasificación. Lo guardado por Sistemas en
     * Configuracion manda; si no hay nada guardado, config/portal.php.
     *
     * @return array<string, string>
     */
    public function aprobadores(): array
    {
        if ($this->aprobadoresLeidos !== null) {
            return $this->aprobadoresLeidos;
        }

        $porDefecto = (array) config('portal.aprobacion_arribo.aprobadores', []);
        $guardados = Configuracion::whereIn('Clave', array_values(self::CLAVES_APROBADOR))->pluck('Valor', 'Clave');

        $resultado = [];
        foreach (self::CLAVES_APROBADOR as $clasificacion => $clave) {
            $resultado[$clasificacion] = self::normalizarCorreo($guardados[$clave] ?? ($porDefecto[$clasificacion] ?? ''));
        }

        return $this->aprobadoresLeidos = $resultado;
    }

    /** @return list<string> */
    public function supervisores(): array
    {
        return self::listaDeCorreos(Configuracion::obtener(
            self::CLAVE_SUPERVISORES,
            (string) config('portal.aprobacion_arribo.supervisores', '')
        ));
    }

    /** Clasificaciones de las que esta persona es la titular. */
    public function clasificacionesDeTitular(Usuario $usuario): array
    {
        $correo = self::normalizarCorreo($usuario->Email);

        if ($correo === '' || $usuario->Tipo_Usuario !== 'Interno') {
            return [];
        }

        return array_keys(array_filter($this->aprobadores(), fn (string $c) => $c === $correo));
    }

    public function esTitular(Usuario $usuario): bool
    {
        return $this->clasificacionesDeTitular($usuario) !== [];
    }

    /** @return Collection<int, DelegacionAprobacionArribo> */
    public function delegacionesDelDia(int $idEmpresa, CarbonInterface $fecha): Collection
    {
        return DelegacionAprobacionArribo::where('Id_Empresa', $idEmpresa)
            ->vigentesEl($fecha)
            ->with(['titular', 'delegado'])
            ->get();
    }

    /**
     * Lo que esta persona puede resolver ese día: sus clasificaciones y las
     * de quienes le delegaron. Valor: null si es propia, o el nombre de
     * quien se la delegó.
     *
     * @return array<string, ?string>
     */
    public function clasificacionesQueResuelve(Usuario $usuario, int $idEmpresa, CarbonInterface $fecha): array
    {
        if ($usuario->Tipo_Usuario !== 'Interno') {
            return [];
        }

        $resultado = array_fill_keys($this->clasificacionesDeTitular($usuario), null);

        $recibidas = $this->delegacionesDelDia($idEmpresa, $fecha)
            ->filter(fn (DelegacionAprobacionArribo $d) => (int) $d->Id_Usuario_Delegado === (int) $usuario->Id_Usuario && $d->titular);

        foreach ($recibidas as $delegacion) {
            foreach ($this->clasificacionesDeTitular($delegacion->titular) as $clasificacion) {
                if (! array_key_exists($clasificacion, $resultado)) {
                    $resultado[$clasificacion] = $delegacion->titular->Nombre_Completo;
                }
            }
        }

        return $resultado;
    }

    /**
     * ¿Le sale el ítem "Aprobaciones de arribo"? Si es titular, siempre
     * (también para delegar); si es delegado, los días de la delegación.
     */
    public function resuelveAlgunaHoy(Usuario $usuario): bool
    {
        if ($usuario->Tipo_Usuario !== 'Interno') {
            return false;
        }

        return $this->esTitular($usuario)
            || DelegacionAprobacionArribo::where('Id_Usuario_Delegado', $usuario->Id_Usuario)->vigentesEl(now())->exists();
    }

    /** ¿Entra a la bandeja de la empresa? */
    public function entraALaBandeja(Usuario $usuario, int $idEmpresa): bool
    {
        return $usuario->esSistemas($idEmpresa)
            || $this->clasificacionesQueResuelve($usuario, $idEmpresa, now()) !== [];
    }

    /** ¿Puede resolver ESTA solicitud? Sistemas, o quien tenga alguna de sus clasificaciones ese día. */
    public function puedeResolver(Usuario $usuario, int $idEmpresa, SolicitudAprobacionArribo $solicitud): bool
    {
        if ($usuario->esSistemas($idEmpresa)) {
            return true;
        }

        $mias = array_keys($this->clasificacionesQueResuelve($usuario, $idEmpresa, $solicitud->Fecha));

        return array_intersect($mias, $solicitud->clasificaciones()) !== [];
    }

    /**
     * Si esta persona resuelve la solicitud en reemplazo de alguien, de quién
     * (para que la tarjeta diga "en reemplazo de X"). Vacío si es propia.
     *
     * @param  array<string, ?string>  $queResuelve
     */
    public static function enReemplazoDe(array $queResuelve, SolicitudAprobacionArribo $solicitud): array
    {
        $propias = [];
        $deOtros = [];

        foreach ($solicitud->clasificaciones() as $clasificacion) {
            if (! array_key_exists($clasificacion, $queResuelve)) {
                continue;
            }

            $queResuelve[$clasificacion] === null ? $propias[] = $clasificacion : $deOtros[] = $queResuelve[$clasificacion];
        }

        return $propias === [] ? array_values(array_unique($deOtros)) : [];
    }

    /**
     * A quién avisar de una solicitud con esas clasificaciones, ese día: una
     * entrada por persona (al que lleva No perecibles y Fruver le llega un
     * solo correo). Si el titular delegó, le llega al delegado y el titular
     * va en copia.
     *
     * @return array<string, array{correo: string, clasificaciones: list<string>, en_reemplazo_de: list<string>, copia: list<string>}>
     */
    public function destinatarios(array $clasificaciones, int $idEmpresa, CarbonInterface $fecha): array
    {
        $aprobadores = $this->aprobadores();
        $delegaciones = $this->delegacionesDelDia($idEmpresa, $fecha);
        $resultado = [];

        foreach (self::ordenar($clasificaciones) as $clasificacion) {
            $titular = $aprobadores[$clasificacion] ?? '';

            if ($titular === '') {
                continue;
            }

            $delegadas = $delegaciones->filter(fn (DelegacionAprobacionArribo $d) => $d->titular && $d->delegado
                && self::normalizarCorreo($d->titular->Email) === $titular);

            if ($delegadas->isEmpty()) {
                $this->sumarDestinatario($resultado, $titular, $clasificacion);

                continue;
            }

            foreach ($delegadas as $delegacion) {
                $this->sumarDestinatario(
                    $resultado,
                    self::normalizarCorreo($delegacion->delegado->Email),
                    $clasificacion,
                    $delegacion->titular->Nombre_Completo,
                    $titular
                );
            }
        }

        // Quien ya recibe el correo directo no va además en copia.
        foreach ($resultado as $correo => $datos) {
            $resultado[$correo]['copia'] = array_values(array_diff($datos['copia'], array_keys($resultado)));
        }

        return $resultado;
    }

    private function sumarDestinatario(array &$resultado, string $correo, string $clasificacion, ?string $enReemplazoDe = null, ?string $copia = null): void
    {
        if ($correo === '') {
            return;
        }

        $resultado[$correo] ??= ['correo' => $correo, 'clasificaciones' => [], 'en_reemplazo_de' => [], 'copia' => []];

        if (! in_array($clasificacion, $resultado[$correo]['clasificaciones'], true)) {
            $resultado[$correo]['clasificaciones'][] = $clasificacion;
        }

        if ($enReemplazoDe !== null && ! in_array($enReemplazoDe, $resultado[$correo]['en_reemplazo_de'], true)) {
            $resultado[$correo]['en_reemplazo_de'][] = $enReemplazoDe;
        }

        if ($copia !== null && $copia !== $correo && ! in_array($copia, $resultado[$correo]['copia'], true)) {
            $resultado[$correo]['copia'][] = $copia;
        }
    }

    // ------------------------------------------------------------------
    // Delegaciones
    // ------------------------------------------------------------------

    /**
     * Lo que muestra la sección "Delegar mis aprobaciones": para el titular,
     * las suyas; para Sistemas, todas; para un delegado, las que recibió.
     */
    public function panelDelegaciones(Usuario $usuario, int $idEmpresa): array
    {
        $esSistemas = $usuario->esSistemas($idEmpresa);
        $misClasificaciones = $this->clasificacionesDeTitular($usuario);
        $hoy = now()->startOfDay();

        $activas = DelegacionAprobacionArribo::where('Id_Empresa', $idEmpresa)
            ->activasDesde($hoy)
            ->with(['titular', 'delegado', 'creador'])
            ->orderBy('Fecha_Desde')
            ->get();

        $visibles = $esSistemas
            ? $activas
            : $activas->filter(fn (DelegacionAprobacionArribo $d) => (int) $d->Id_Usuario_Titular === (int) $usuario->Id_Usuario
                || (int) $d->Id_Usuario_Delegado === (int) $usuario->Id_Usuario);

        if (! $esSistemas && $misClasificaciones === [] && $visibles->isEmpty()) {
            throw new AccessDeniedHttpException('Las delegaciones son de quienes aprueban los arribos.');
        }

        $aprobadores = $this->aprobadores();
        $correosTitulares = array_values(array_unique(array_filter($aprobadores)));
        $supervisores = $this->supervisores();
        $cuentas = $this->cuentas(array_merge($correosTitulares, $supervisores), $idEmpresa);

        $titulares = collect($correosTitulares)
            ->filter(fn ($correo) => $esSistemas || $correo === self::normalizarCorreo($usuario->Email))
            ->map(fn ($correo) => [
                'id_usuario' => ($cuentas[$correo] ?? null)?->Id_Usuario,
                'nombre' => ($cuentas[$correo] ?? null)?->Nombre_Completo,
                'correo' => $correo,
                'tiene_cuenta' => isset($cuentas[$correo]),
                'clasificaciones' => array_keys(array_filter($aprobadores, fn ($c) => $c === $correo)),
            ])
            ->values();

        $candidatos = collect(array_unique(array_merge($supervisores, $correosTitulares)))
            ->map(fn ($correo) => [
                'id_usuario' => ($cuentas[$correo] ?? null)?->Id_Usuario,
                'nombre' => ($cuentas[$correo] ?? null)?->Nombre_Completo,
                'correo' => $correo,
                'tiene_cuenta' => isset($cuentas[$correo]),
                'es_aprobador' => in_array($correo, $correosTitulares, true),
            ])
            ->values();

        return [
            'es_sistemas' => $esSistemas,
            'mis_clasificaciones' => $misClasificaciones,
            'puede_delegar' => $esSistemas || $misClasificaciones !== [],
            'max_dias' => $this->maxDias(),
            'titulares' => $titulares,
            'candidatos' => $candidatos,
            'delegaciones' => $visibles->map(fn (DelegacionAprobacionArribo $d) => $this->serializarDelegacion($d, $usuario, $esSistemas, $hoy))->values(),
        ];
    }

    public function crearDelegacion(Usuario $usuario, int $idEmpresa, array $entrada): DelegacionAprobacionArribo
    {
        $datos = Validator::make($entrada, [
            'id_usuario_delegado' => ['required', 'integer'],
            'id_usuario_titular' => ['nullable', 'integer'],
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ], [], [
            'id_usuario_delegado' => 'persona que te reemplaza',
            'desde' => 'desde',
            'hasta' => 'hasta',
        ])->validate();

        $esSistemas = $usuario->esSistemas($idEmpresa);

        // Un titular delega lo suyo; Sistemas puede hacerlo en nombre de un
        // titular (por ejemplo si se enfermó y no puede entrar al portal).
        $titular = $usuario;
        if (! empty($datos['id_usuario_titular']) && (int) $datos['id_usuario_titular'] !== (int) $usuario->Id_Usuario) {
            if (! $esSistemas) {
                throw new AccessDeniedHttpException('Solo puedes delegar tus propias aprobaciones.');
            }

            $titular = Usuario::find($datos['id_usuario_titular']);
        }

        if (! $titular || ! $this->esTitular($titular)) {
            throw ValidationException::withMessages([
                'id_usuario_titular' => [$titular === $usuario
                    ? 'No tienes aprobaciones de arribo a tu cargo para delegar.'
                    : 'Esa persona no tiene aprobaciones de arribo a su cargo.'],
            ]);
        }

        $delegado = Usuario::find($datos['id_usuario_delegado']);
        $correoDelegado = self::normalizarCorreo($delegado?->Email);
        $permitidos = array_unique(array_merge($this->supervisores(), array_values(array_filter($this->aprobadores()))));

        if (! $delegado || ! in_array($correoDelegado, $permitidos, true) || ! isset($this->cuentas([$correoDelegado], $idEmpresa)[$correoDelegado])) {
            throw ValidationException::withMessages([
                'id_usuario_delegado' => ['Solo se puede delegar a un supervisor de la lista o al otro aprobador, con cuenta activa en el portal.'],
            ]);
        }

        if ((int) $delegado->Id_Usuario === (int) $titular->Id_Usuario) {
            throw ValidationException::withMessages([
                'id_usuario_delegado' => ['Elige a otra persona: no puedes delegarte a ti mismo.'],
            ]);
        }

        $hoy = now()->startOfDay();
        $desde = Carbon::parse($datos['desde'])->startOfDay();
        $hasta = Carbon::parse($datos['hasta'])->startOfDay();

        if ($desde->lt($hoy)) {
            throw ValidationException::withMessages(['desde' => ['La delegación no puede empezar en un día que ya pasó.']]);
        }

        if ($desde->diffInDays($hasta) + 1 > $this->maxDias()) {
            throw ValidationException::withMessages(['hasta' => ['Una delegación puede durar hasta ' . $this->maxDias() . ' días.']]);
        }

        $seCruza = DelegacionAprobacionArribo::where('Id_Empresa', $idEmpresa)
            ->where('Id_Usuario_Titular', $titular->Id_Usuario)
            ->where('Id_Usuario_Delegado', $delegado->Id_Usuario)
            ->whereNull('Fecha_Anulacion')
            ->whereDate('Fecha_Desde', '<=', $hasta->toDateString())
            ->whereDate('Fecha_Hasta', '>=', $desde->toDateString())
            ->exists();

        if ($seCruza) {
            throw ValidationException::withMessages([
                'desde' => ['Ya hay una delegación a ' . $delegado->Nombre_Completo . ' que cubre esos días.'],
            ]);
        }

        return DelegacionAprobacionArribo::create([
            'Id_Empresa' => $idEmpresa,
            'Id_Usuario_Titular' => $titular->Id_Usuario,
            'Id_Usuario_Delegado' => $delegado->Id_Usuario,
            'Fecha_Desde' => $desde,
            'Fecha_Hasta' => $hasta,
            'Creado_Por' => $usuario->Id_Usuario,
            'Fecha_Creacion' => now(),
        ])->load(['titular', 'delegado']);
    }

    public function anularDelegacion(Usuario $usuario, int $idEmpresa, int $idDelegacion): void
    {
        $delegacion = DelegacionAprobacionArribo::where('Id_Empresa', $idEmpresa)->find($idDelegacion);

        if (! $delegacion) {
            throw new NotFoundHttpException('Esa delegación no existe.');
        }

        $puede = $usuario->esSistemas($idEmpresa)
            || (int) $delegacion->Id_Usuario_Titular === (int) $usuario->Id_Usuario
            || (int) $delegacion->Creado_Por === (int) $usuario->Id_Usuario;

        if (! $puede) {
            throw new AccessDeniedHttpException('Solo quien delegó (o Sistemas) puede quitar una delegación.');
        }

        if ($delegacion->Fecha_Anulacion !== null || $delegacion->Fecha_Hasta->lt(now()->startOfDay())) {
            throw ValidationException::withMessages(['delegacion' => ['Esa delegación ya no está activa.']]);
        }

        $delegacion->forceFill([
            'Anulado_Por' => $usuario->Id_Usuario,
            'Fecha_Anulacion' => now(),
        ])->save();
    }

    private function serializarDelegacion(DelegacionAprobacionArribo $d, Usuario $usuario, bool $esSistemas, CarbonInterface $hoy): array
    {
        return [
            'id_delegacion' => $d->Id_Delegacion_Aprobacion_Arribo,
            'titular' => ['id_usuario' => $d->Id_Usuario_Titular, 'nombre' => $d->titular?->Nombre_Completo, 'correo' => self::normalizarCorreo($d->titular?->Email)],
            'delegado' => ['id_usuario' => $d->Id_Usuario_Delegado, 'nombre' => $d->delegado?->Nombre_Completo, 'correo' => self::normalizarCorreo($d->delegado?->Email)],
            'clasificaciones' => $d->titular ? $this->clasificacionesDeTitular($d->titular) : [],
            'desde' => $d->Fecha_Desde->toDateString(),
            'hasta' => $d->Fecha_Hasta->toDateString(),
            'vigente_hoy' => $d->Fecha_Desde->lte($hoy) && $d->Fecha_Hasta->gte($hoy),
            'creado_por' => $d->creador?->Nombre_Completo,
            'puede_anular' => $esSistemas
                || (int) $d->Id_Usuario_Titular === (int) $usuario->Id_Usuario
                || (int) $d->Creado_Por === (int) $usuario->Id_Usuario,
        ];
    }

    private function maxDias(): int
    {
        return max(1, (int) config('portal.aprobacion_arribo.max_dias_delegacion', 31));
    }

    // ------------------------------------------------------------------
    // Configuración (Sistemas)
    // ------------------------------------------------------------------

    private function verificarSistemas(Usuario $usuario, int $idEmpresa): void
    {
        if (! $usuario->esSistemas($idEmpresa)) {
            throw new AccessDeniedHttpException('Solo Sistemas cambia quién aprueba los arribos.');
        }
    }

    public function configuracion(Usuario $usuario, int $idEmpresa): array
    {
        $this->verificarSistemas($usuario, $idEmpresa);

        $aprobadores = $this->aprobadores();
        $supervisores = $this->supervisores();
        $cuentas = $this->cuentas(array_merge(array_values($aprobadores), $supervisores), $idEmpresa);

        $persona = fn (string $correo) => [
            'id_usuario' => ($cuentas[$correo] ?? null)?->Id_Usuario,
            'correo' => $correo,
            'nombre' => ($cuentas[$correo] ?? null)?->Nombre_Completo,
            'tiene_cuenta' => isset($cuentas[$correo]),
        ];

        return [
            'aprobadores' => collect($aprobadores)
                ->map(fn ($correo, $clasificacion) => ['clasificacion' => $clasificacion, 'etiqueta' => self::ETIQUETAS[$clasificacion]] + $persona($correo))
                ->values(),
            'supervisores' => collect($supervisores)->map($persona)->values(),
        ];
    }

    public function guardarConfiguracion(Usuario $usuario, int $idEmpresa, array $entrada): array
    {
        $this->verificarSistemas($usuario, $idEmpresa);

        $reglas = ['supervisores' => ['present', 'array', 'max:20'], 'supervisores.*' => ['required', 'email', 'max:150']];
        foreach (HorarioEntregaProveedor::CLASIFICACIONES as $clasificacion) {
            $reglas["aprobadores.{$clasificacion}"] = ['required', 'email', 'max:150'];
        }

        $datos = Validator::make($entrada, $reglas, [], [
            'aprobadores.Perecibles' => 'aprobador de Perecibles',
            'aprobadores.No_Perecibles' => 'aprobador de No perecibles',
            'aprobadores.Fruver' => 'aprobador de Fruver',
            'supervisores.*' => 'correo del supervisor',
        ])->validate();

        $supervisores = self::listaDeCorreos(implode(',', $datos['supervisores']));
        $texto = implode(',', $supervisores);

        if (strlen($texto) > self::LARGO_MAXIMO_SUPERVISORES) {
            throw ValidationException::withMessages(['supervisores' => ['La lista de supervisores es demasiado larga (hasta 500 caracteres en total).']]);
        }

        DB::transaction(function () use ($datos, $texto, $usuario) {
            foreach (self::CLAVES_APROBADOR as $clasificacion => $clave) {
                Configuracion::establecer($clave, self::normalizarCorreo($datos['aprobadores'][$clasificacion]), $usuario->Id_Usuario);
            }

            Configuracion::establecer(self::CLAVE_SUPERVISORES, $texto, $usuario->Id_Usuario);
        });

        $this->aprobadoresLeidos = null;

        return $this->configuracion($usuario, $idEmpresa);
    }

    /**
     * Cuenta interna activa, con acceso a la empresa, de cada correo.
     *
     * @return array<string, Usuario>
     */
    private function cuentas(array $correos, int $idEmpresa): array
    {
        $correos = array_values(array_unique(array_filter(array_map([self::class, 'normalizarCorreo'], $correos))));

        if ($correos === []) {
            return [];
        }

        return Usuario::where('Tipo_Usuario', 'Interno')
            ->where('Activo', 1)
            ->whereIn(DB::raw('LOWER(LTRIM(RTRIM(Email)))'), $correos)
            ->whereHas('usuarioEmpresas', fn ($q) => $q->where('Id_Empresa', $idEmpresa)->where('Activo', true))
            ->get()
            ->keyBy(fn (Usuario $u) => self::normalizarCorreo($u->Email))
            ->all();
    }
}
