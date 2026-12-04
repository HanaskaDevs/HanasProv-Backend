<?php

namespace App\Modules\Horarios_Entrega\Services;

use App\Models\Empresa;
use App\Modules\Proveedores\Models\Proveedor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ¿TIENE EL PROVEEDOR UNA ORDEN PARA ESE DÍA? (04-dic-2026, pedido del usuario)
 *
 * Un proveedor puede tener horario en el calendario semanal y, ese día, no
 * tener ninguna orden de compra que entregar. Antes la app del Guardia lo
 * mostraba igual y, al pasar la hora, lo pintaba como Rechazado / "No
 * llegó", como si hubiera faltado. Ahora se mira el espejo de BC
 * (BC_Cab_Pedido_Compra) con la entrega esperada (Fecha_Recepcion_Esperada)
 * de ese día, enganchado por RUC igual que el Historial de horarios
 * (HistorialHorarioProveedorService::datosBc).
 *
 * De paso devuelve las BODEGAS (Cod_Almacen) de esas órdenes: con eso el
 * buscador del Guardia muestra juntos los ingresos de un proveedor que
 * entrega el mismo día en dos almacenes.
 *
 * REGLA CONSERVADORA: solo se afirma "sin orden" cuando el proveedor SÍ se
 * encontró en BC (su RUC tiene ficha) y ninguna de sus fichas tiene una
 * orden con entrega ese día. Si no tiene RUC, el RUC no está en BC o la
 * consulta falla, el resultado es "no se sabe" (conocido = false) y la
 * pantalla se comporta como antes. Mejor mostrar de más que esconder a un
 * proveedor que sí viene.
 */
class PedidosDelDiaService
{
    /** Tope de valores por whereIn (SQL Server admite 2100 parámetros por consulta). */
    private const TANDA = 1000;

    /**
     * @param  Collection<int, Proveedor>  $proveedores
     * @return array<int, array{conocido: bool, con_pedido: bool, bodegas: list<string>, pedidos: list<string>}>
     *         por Id_Proveedor; los que no aparecen = no se sabe
     */
    public function porProveedor(int $idEmpresa, Collection $proveedores, string $fecha): array
    {
        $empresaBc = trim((string) Empresa::whereKey($idEmpresa)->value('Empresa_BC'));

        // RUC -> ids de proveedor del portal (un RUC puede repetirse entre
        // empresas, no dentro de la misma: índice UQ_Proveedor_Empresa_Ruc).
        $idsPorRuc = [];
        foreach ($proveedores->filter() as $p) {
            $ruc = trim((string) $p->Ruc);
            if ($ruc !== '') {
                $idsPorRuc[$ruc][] = (int) $p->Id_Proveedor;
            }
        }

        if ($empresaBc === '' || $idsPorRuc === []) {
            return [];
        }

        try {
            // Las claves numéricas de un arreglo PHP se vuelven enteros: se
            // pasan como texto para que el whereIn compare contra NVARCHAR.
            $rucs = array_map('strval', array_keys($idsPorRuc));

            $fichas = collect($rucs)->chunk(self::TANDA)->flatMap(fn (Collection $tanda) => DB::table('BC_Ficha_Proveedor')
                ->where('Empresa', $empresaBc)
                ->whereIn('Nro_Identificacion', $tanda->values()->all())
                ->get(['Nro_Proveedor', 'Nro_Identificacion']));

            $nros = $fichas->pluck('Nro_Proveedor')->map(fn ($n) => trim((string) $n))->filter()->unique()->values();

            $ordenes = $nros->chunk(self::TANDA)->flatMap(fn (Collection $tanda) => DB::table('BC_Cab_Pedido_Compra')
                ->where('Empresa', $empresaBc)
                ->whereIn('Nro_Proveedor', $tanda->values()->all())
                ->whereRaw('CONVERT(date, Fecha_Recepcion_Esperada) = CONVERT(date, ?)', [$fecha])
                ->get(['Nro_Proveedor', 'Nro_Pedido', 'Cod_Almacen']))
                ->groupBy(fn ($o) => trim((string) $o->Nro_Proveedor));
        } catch (\Throwable $e) {
            Log::warning('PedidosDelDiaService: no se pudo leer el espejo de BC; se muestra todo como antes.', [
                'empresa' => $idEmpresa,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $resultado = [];

        foreach ($fichas->groupBy(fn ($f) => trim((string) $f->Nro_Identificacion)) as $ruc => $delRuc) {
            $delProveedor = $delRuc->flatMap(fn ($f) => $ordenes->get(trim((string) $f->Nro_Proveedor), collect()));

            $info = [
                'conocido' => true,
                'con_pedido' => $delProveedor->isNotEmpty(),
                'bodegas' => $delProveedor->map(fn ($o) => trim((string) $o->Cod_Almacen))->filter()->unique()->sort()->values()->all(),
                'pedidos' => $delProveedor->map(fn ($o) => trim((string) $o->Nro_Pedido))->filter()->unique()->sort()->values()->all(),
            ];

            foreach ($idsPorRuc[(string) $ruc] ?? [] as $idProveedor) {
                $resultado[$idProveedor] = $info;
            }
        }

        return $resultado;
    }
}
