<?php

namespace App\Modules\Facturas\Services;

use App\Models\Empresa;
use App\Modules\Auth\Models\Usuario;
use App\Modules\Proveedores\Models\Proveedor;
use App\Modules\Proveedores\Services\BusinessCentralClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Facturas y notas de crédito del proveedor, pendientes de pago y pagadas
 * (pedido del usuario, 15-dic-2026).
 *
 * DE DÓNDE SALEN. De los movimientos de proveedor de Business Central,
 * leídos EN VIVO (config bc.servicios.movs_proveedor). Cada factura trae su
 * importe pendiente: en cero, está pagada. No hay copia en la base del
 * portal a propósito: una copia atrasada le diría "pendiente" a una factura
 * que Hanaska ya pagó.
 *
 * QUIÉN VE QUÉ. Solo el proveedor, y solo lo suyo. El código de proveedor
 * de BC nunca viene de la petición: se resuelve acá por el RUC de su ficha
 * (Empresa.Empresa_BC + Proveedor.Ruc = BC_Ficha_Proveedor.Nro_Identificacion),
 * igual que el resto del portal.
 *
 * POR QUÉ ADEMÁS SE VERIFICA EL CORREO. El RUC de la ficha lo escribe el
 * propio proveedor (en la activación y en "Mi Ficha"), y lo único que se
 * comprueba es que no lo tenga otro proveedor del portal. Para pedidos eso
 * era tolerable; para cuentas por pagar no: bastaría escribir el RUC de un
 * competidor para ver cuánto le compra Hanaska y cuándo le paga. Por eso se
 * exige una segunda prueba que el proveedor NO controla: que el correo de su
 * cuenta (el que Hanaska invitó, y al que le llegó el código de activación)
 * figure en la ficha de ese proveedor en BC. Ver estaVerificado().
 */
class FacturasProveedorService
{
    public const VISTA_PENDIENTES = 'pendientes';

    public const VISTA_PAGADAS = 'pagadas';

    /** Lo que se le pide a BC: solo lo que se muestra. */
    private const CAMPOS = 'Entry_No,Vendor_No,Posting_Date,Document_Date,Document_Type,Document_No,'
        .'External_Document_No,Description,Currency_Code,Original_Amount,Remaining_Amount,Due_Date,Open,Closed_at_Date';

    public function __construct(protected BusinessCentralClient $bc) {}

    /**
     * @param  string  $vista  'pendientes' | 'pagadas'
     * @param  ?string  $desde  Solo 'pagadas': fecha de pago desde (Y-m-d).
     * @param  ?string  $hasta  Solo 'pagadas': fecha de pago hasta (Y-m-d).
     * @param  bool  $actualizar  El botón "Actualizar": se salta la caché.
     * @return array<string, mixed>
     */
    public function consultar(
        Usuario $usuario,
        int $idEmpresaActiva,
        string $vista,
        ?string $desde = null,
        ?string $hasta = null,
        bool $actualizar = false
    ): array {
        if (! in_array($vista, [self::VISTA_PENDIENTES, self::VISTA_PAGADAS], true)) {
            throw new \InvalidArgumentException("Vista de facturas no válida: {$vista}");
        }

        $proveedor = $this->miProveedor($usuario, $idEmpresaActiva);

        if (! config('portal.facturas.habilitado')) {
            throw new ServiceUnavailableHttpException(null, 'La consulta de facturas no está disponible por el momento.');
        }

        [$desde, $hasta] = $vista === self::VISTA_PAGADAS ? $this->rango($desde, $hasta) : [null, null];
        $base = ['vista' => $vista, 'desde' => $desde, 'hasta' => $hasta];

        $empresa = Empresa::find($idEmpresaActiva);
        $compania = trim((string) $empresa?->Codigo_Company_BC);
        $fichas = $this->fichasBc($proveedor, $empresa);
        $codigos = $this->codigos($fichas);

        // Todavía no existe como proveedor en BC (o la empresa no está
        // enlazada): no hay nada que consultar, y no es un error.
        if ($compania === '' || $codigos === []) {
            return [...$base, ...$this->vacio('sin_registros')];
        }

        if (! $this->estaVerificado($usuario, $fichas)) {
            return [...$base, ...$this->vacio('sin_verificar')];
        }

        return [...$base, 'estado' => 'ok', ...$this->datos($proveedor, $compania, $codigos, $vista, $desde, $hasta, $actualizar)];
    }

    /**
     * El correo de la cuenta tiene que figurar en la ficha del proveedor en
     * BC, o compartir con ella un dominio propio (ventas@empresa.com y
     * cobranzas@empresa.com son la misma empresa; dos @gmail.com no).
     *
     * Se usa el correo de la CUENTA (Usuario.Email) y no el de la ficha del
     * portal (Proveedor.Email): este último lo edita el proveedor, así que
     * no prueba nada. Tampoco vale el estado Aprobado: el RUC se puede
     * seguir cambiando después (guardarSeccion1 no lo bloquea).
     *
     * Quien no pasa no se queda afuera para siempre: Compras actualiza el
     * correo en la ficha del proveedor en BC y la copia del portal se
     * refresca sola (dos veces al día).
     *
     * @param  Collection<int, object>  $fichas
     */
    public function estaVerificado(Usuario $usuario, Collection $fichas): bool
    {
        if (! config('portal.facturas.exigir_verificacion')) {
            return true;
        }

        $correo = mb_strtolower(trim((string) $usuario->Email));

        if ($correo === '' || ! str_contains($correo, '@')) {
            return false;
        }

        // Una ficha de BC puede traer varios correos en el mismo campo,
        // separados por ; , / o espacios.
        $correosBc = $fichas
            ->flatMap(fn ($f) => preg_split('/[;,\/\s]+/', mb_strtolower((string) $f->Email)) ?: [])
            ->filter(fn ($c) => str_contains($c, '@'))
            ->unique()
            ->values();

        if ($correosBc->contains($correo)) {
            return true;
        }

        $dominio = substr(strrchr($correo, '@'), 1);

        if ($dominio === '' || in_array($dominio, config('portal.facturas.dominios_genericos', []), true)) {
            return false;
        }

        return $correosBc->contains(fn ($c) => substr(strrchr($c, '@'), 1) === $dominio);
    }

    /**
     * @param  array<int, string>  $codigos
     * @return array<string, mixed>
     */
    protected function datos(Proveedor $proveedor, string $compania, array $codigos, string $vista, ?string $desde, ?string $hasta, bool $actualizar): array
    {
        // Los códigos van en la clave: si a un RUC se le agrega una ficha en
        // BC, la respuesta guardada con los códigos viejos deja de servir.
        $clave = 'facturas:v1:'.$proveedor->Id_Proveedor.':'.$vista.':'.md5(implode('|', [$compania, ...$codigos, (string) $desde, (string) $hasta]));
        $guardado = Cache::get($clave);
        $frescoHasta = now()->subMinutes((int) config('portal.facturas.cache_minutos'));

        // "Actualizar" se salta la caché, pero no más de una vez por minuto:
        // un proveedor apretando el botón sin parar no debe convertirse en
        // una ráfaga de consultas a BC.
        $minimoEntreConsultas = $actualizar ? now()->subMinute() : $frescoHasta;

        if (is_array($guardado) && Carbon::parse($guardado['obtenido_en'])->gte($minimoEntreConsultas)) {
            return $this->presentar($guardado, false);
        }

        try {
            $filas = $this->bc->leerTodo($compania, config('bc.servicios.movs_proveedor'), [
                '$filter' => $this->filtro($codigos, $vista, $desde, $hasta),
                '$select' => self::CAMPOS,
            ], config('bc.entorno_lectura'));
        } catch (Throwable $e) {
            Log::warning('Facturas: no se pudo consultar BC', [
                'id_proveedor' => $proveedor->Id_Proveedor,
                'vista' => $vista,
                'error' => $e->getMessage(),
            ]);

            // BC caído o lento: mejor la última respuesta buena, avisando de
            // cuándo es, que una pantalla de error.
            if (is_array($guardado)) {
                return $this->presentar($guardado, true);
            }

            throw new ServiceUnavailableHttpException(60, 'No pudimos consultar sus facturas en este momento. Intente de nuevo en unos minutos.');
        }

        $nuevo = ['obtenido_en' => now()->toIso8601String(), 'filas' => $this->reducir($filas)];
        Cache::put($clave, $nuevo, now()->addHours(max(1, (int) config('portal.facturas.respaldo_horas'))));

        return $this->presentar($nuevo, false);
    }

    /**
     * @param  array<int, string>  $codigos
     */
    protected function filtro(array $codigos, string $vista, ?string $desde, ?string $hasta): string
    {
        // Comilla simple duplicada: el escape de OData. Los códigos ya
        // vienen de la base y pasaron por un patrón (ver codigos()), esto es
        // el cinturón además de los tirantes.
        $proveedores = implode(' or ', array_map(fn ($c) => "Vendor_No eq '".str_replace("'", "''", $c)."'", $codigos));

        $partes = [
            "({$proveedores})",
            "(Document_Type eq 'Invoice' or Document_Type eq 'Credit Memo')",
            // Un movimiento revertido es un registro anulado: no es una
            // factura que se le deba ni que se le haya pagado.
            'Reversed eq false',
        ];

        if ($vista === self::VISTA_PENDIENTES) {
            $partes[] = 'Open eq true';
        } else {
            // "Pagadas entre" = por la fecha en que quedó en cero.
            $partes[] = 'Open eq false';
            $partes[] = "Closed_at_Date ge {$desde}";
            $partes[] = "Closed_at_Date le {$hasta}";
        }

        return implode(' and ', $partes);
    }

    /**
     * Se guarda en caché solo lo que se usa, ya con los nombres del portal.
     *
     * SIGNOS. En BC la factura de compra es negativa (se le debe al
     * proveedor) y la nota de crédito positiva. Acá se dan vuelta para que
     * el proveedor lea lo natural: la factura suma y la nota de crédito
     * resta de lo que tiene por cobrar.
     *
     * @param  array<int, array<string, mixed>>  $filas
     * @return array<int, array<string, mixed>>
     */
    protected function reducir(array $filas): array
    {
        return array_map(function (array $f) {
            $valor = round(-1 * (float) ($f['Original_Amount'] ?? 0), 2);
            $pendiente = round(-1 * (float) ($f['Remaining_Amount'] ?? 0), 2);
            $descripcion = trim((string) ($f['Description'] ?? ''));

            return [
                'id' => (int) ($f['Entry_No'] ?? 0),
                'tipo' => ($f['Document_Type'] ?? '') === 'Credit Memo' ? 'nota_credito' : 'factura',
                'numero' => $this->numeroLegible((string) ($f['External_Document_No'] ?? '')),
                'referencia' => trim((string) ($f['Document_No'] ?? '')),
                // "Pedido CP-PD-0000039519": el número que el proveedor ve
                // en su pantalla de Pedidos. Otras descripciones son notas
                // internas y no se muestran.
                'pedido' => preg_match('/^Pedido\s+(\S+)/iu', $descripcion, $m) ? $m[1] : null,
                'fecha_emision' => $this->fecha($f['Document_Date'] ?? null),
                'fecha_registro' => $this->fecha($f['Posting_Date'] ?? null),
                'fecha_vencimiento' => $this->fecha($f['Due_Date'] ?? null),
                'fecha_pago' => empty($f['Open']) ? $this->fecha($f['Closed_at_Date'] ?? null) : null,
                'moneda' => trim((string) ($f['Currency_Code'] ?? '')) ?: 'USD',
                'valor' => $valor,
                'pendiente' => $pendiente,
                'abierta' => (bool) ($f['Open'] ?? false),
            ];
        }, $filas);
    }

    /**
     * Estados, totales y orden se calculan al PRESENTAR y no al guardar:
     * "vencida" depende del día de hoy, y la misma respuesta guardada puede
     * servirse pasada la medianoche.
     *
     * @param  array{obtenido_en: string, filas: array<int, array<string, mixed>>}  $guardado
     * @return array<string, mixed>
     */
    protected function presentar(array $guardado, bool $desactualizado): array
    {
        $hoy = now()->toDateString();

        $documentos = collect($guardado['filas'])->map(function (array $d) use ($hoy) {
            $esFactura = $d['tipo'] === 'factura';
            $vence = $d['fecha_vencimiento'];

            $d['estado'] = match (true) {
                ! $d['abierta'] => $esFactura ? 'pagada' : 'aplicada',
                ! $esFactura => 'por_aplicar',
                $vence !== null && $vence < $hoy => 'vencida',
                default => 'pendiente',
            };

            // Lo que ya se descontó de la factura sin ser el pago final:
            // retenciones, abonos y notas de crédito cruzadas.
            $d['descontado'] = round($d['valor'] - $d['pendiente'], 2);
            $d['dias_para_vencer'] = $d['abierta'] && $esFactura && $vence !== null
                ? (int) Carbon::parse($hoy)->diffInDays(Carbon::parse($vence), false)
                : null;

            unset($d['abierta']);

            return $d;
        });

        $abiertas = $documentos->whereIn('estado', ['pendiente', 'vencida', 'por_aplicar']);
        $facturasAbiertas = $abiertas->where('tipo', 'factura');

        return [
            'actualizado_en' => $guardado['obtenido_en'],
            'desactualizado' => $desactualizado,
            'moneda' => $documentos->first()['moneda'] ?? 'USD',
            'resumen' => [
                'total_pendiente' => round($abiertas->sum('pendiente'), 2),
                'total_vencido' => round($facturasAbiertas->where('estado', 'vencida')->sum('pendiente'), 2),
                'total_por_vencer' => round($facturasAbiertas->where('estado', 'pendiente')->sum('pendiente'), 2),
                'total_notas_credito' => round(abs($abiertas->where('tipo', 'nota_credito')->sum('pendiente')), 2),
                'cantidad_facturas' => $facturasAbiertas->count(),
                'cantidad_vencidas' => $facturasAbiertas->where('estado', 'vencida')->count(),
                'proximo_vencimiento' => $facturasAbiertas->where('estado', 'pendiente')->min('fecha_vencimiento'),
                'total_pagado' => round($documentos->where('estado', 'pagada')->sum('valor'), 2),
                'cantidad_pagadas' => $documentos->where('estado', 'pagada')->count(),
            ],
            'documentos' => $documentos
                // Una respuesta es toda de pendientes o toda de pagadas.
                // Pendientes: lo que vence primero, arriba. Pagadas: lo
                // último que se pagó, arriba.
                ->sort(fn (array $a, array $b) => ($a['fecha_pago'] ?? $b['fecha_pago']) !== null
                    ? [$b['fecha_pago'] ?? '', $b['id']] <=> [$a['fecha_pago'] ?? '', $a['id']]
                    : [$a['fecha_vencimiento'] ?? '9999-12-31', $a['id']] <=> [$b['fecha_vencimiento'] ?? '9999-12-31', $b['id']])
                ->values()
                ->all(),
        ];
    }

    /** @return array<string, mixed> */
    protected function vacio(string $estado): array
    {
        return [
            'estado' => $estado,
            ...$this->presentar(['obtenido_en' => now()->toIso8601String(), 'filas' => []], false),
        ];
    }

    /**
     * Rango de la pestaña de pagadas. El controller ya validó formato y
     * tope; acá solo se completan los valores por defecto.
     *
     * @return array{0: string, 1: string}
     */
    protected function rango(?string $desde, ?string $hasta): array
    {
        $hasta = $hasta ? Carbon::parse($hasta) : now();
        $desde = $desde ? Carbon::parse($desde) : $hasta->copy()->subDays((int) config('portal.facturas.dias_pagadas'));

        return [$desde->toDateString(), $hasta->toDateString()];
    }

    /**
     * Las fichas de BC con el RUC del proveedor. Pueden ser varias (pasa:
     * una "INACTIVO ..." y otra vigente): son la misma empresa, así que sus
     * facturas se muestran juntas.
     *
     * @return Collection<int, object>
     */
    protected function fichasBc(Proveedor $proveedor, ?Empresa $empresa): Collection
    {
        $ruc = trim((string) $proveedor->Ruc);
        $empresaBc = trim((string) $empresa?->Empresa_BC);

        if ($ruc === '' || $empresaBc === '') {
            return collect();
        }

        return DB::table('BC_Ficha_Proveedor')
            ->where('Empresa', $empresaBc)
            ->where('Nro_Identificacion', $ruc)
            ->get(['Nro_Proveedor', 'Email']);
    }

    /**
     * @param  Collection<int, object>  $fichas
     * @return array<int, string>
     */
    protected function codigos(Collection $fichas): array
    {
        return $fichas
            ->map(fn ($f) => mb_strtoupper(trim((string) $f->Nro_Proveedor)))
            // Un código de proveedor de BC: letras, números y guiones. Lo
            // que no tenga esa forma no se manda a BC dentro de un filtro.
            ->filter(fn ($c) => preg_match('/^[A-Z0-9][A-Z0-9._\- ]{0,19}$/', $c) === 1)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /** "001004000001570" -> "001-004-000001570", como lo imprime la factura. */
    protected function numeroLegible(string $numero): string
    {
        $numero = trim($numero);

        return preg_match('/^(\d{3})(\d{3})(\d{9})$/', $numero, $m) ? "{$m[1]}-{$m[2]}-{$m[3]}" : $numero;
    }

    /** BC manda '0001-01-01' cuando la fecha está vacía. */
    protected function fecha(mixed $valor): ?string
    {
        $valor = substr(trim((string) $valor), 0, 10);

        return $valor === '' || $valor < '1900-01-01' ? null : $valor;
    }

    protected function miProveedor(Usuario $usuario, int $idEmpresaActiva): Proveedor
    {
        if ($usuario->Tipo_Usuario !== 'Proveedor') {
            throw new AccessDeniedHttpException('Solo los proveedores consultan sus propias facturas.');
        }

        $proveedor = $usuario->proveedores()->where('Proveedor.Id_Empresa', $idEmpresaActiva)->first();

        if (! $proveedor) {
            throw new NotFoundHttpException('Este usuario no tiene un Proveedor asociado a la empresa activa.');
        }

        return $proveedor;
    }
}
