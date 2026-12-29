<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cada 30 minutos, pone en Detalle_Pedido_Compra.Cantidad_Recibida el valor
 * MÁS RECIENTE (por Fecha_Registro) de BC_Pedido_Compra_Fill_Rate para cada
 * línea. Esa tabla entrega la cantidad ACUMULADA recibida hasta ese momento
 * (no es incremental), así que nunca se suma: se reemplaza por el último
 * valor conocido. Corre sobre pedidos Abiertos y Cerrados por igual.
 *
 * POR QUÉ YA NO HAY VENTANA DE 5 DÍAS (29-dic-2026): antes solo se revisaban
 * los pedidos con Fecha_Registro_BC de los últimos 5 días. Pero BC anota la
 * recepción cuando el producto llega, y eso puede pasar después: el pedido
 * CP-PD-0000033353 se registró el 23-oct, llegó el 28-oct y BC lo informó
 * el 2-nov, cuando el pedido ya había salido de la ventana. Quedó en 0 %
 * para el proveedor aunque se entregó completo. El 29-dic había 2 354 líneas
 * (657 pedidos) en esa situación.
 *
 * Ahora se compara cada línea contra su último registro del Fill Rate, sin
 * importar la fecha del pedido, y se actualizan SOLO las que difieren. Es un
 * único UPDATE por empresa (antes era una consulta por línea), así que en una
 * corrida normal toca muy pocas filas y la transacción dura poco: importa
 * porque la base no tiene READ_COMMITTED_SNAPSHOT y un UPDATE largo hace
 * esperar a las pantallas que leen pedidos.
 *
 * El Fill Rate guarda hasta 20 decimales y la columna del portal 2: se compara
 * contra el valor redondeado, o esas líneas se reescribirían en cada corrida.
 *
 * --simular: solo cuenta lo que cambiaría, sin escribir.
 * --empresa=ID: solo esa empresa del portal. Lo usan las pruebas, para que el
 *   UPDATE no bloquee filas reales de la base mientras dura su transacción.
 */
class ActualizarCantidadesRecibidasCommand extends Command
{
    protected $signature = 'pedidos:actualizar-cantidades-recibidas {--simular : solo contar las líneas que cambiarían}
        {--empresa= : Id_Empresa del portal; sin esto, todas}';

    protected $description = 'Actualiza la cantidad recibida de las líneas de pedido desde BC_Pedido_Compra_Fill_Rate.';

    public function handle(): int
    {
        $simular = (bool) $this->option('simular');
        $totalLineas = 0;
        $totalPedidos = 0;

        $empresas = Empresa::query()
            ->whereNotNull('Empresa_BC')
            ->when($this->option('empresa'), fn ($q, $id) => $q->where('Id_Empresa', (int) $id))
            ->get(['Id_Empresa', 'Empresa_BC']);

        foreach ($empresas as $empresa) {
            $empresaBc = trim((string) $empresa->Empresa_BC);

            if ($empresaBc === '') {
                continue;
            }

            // Último registro del Fill Rate por línea, cruzado por la llave real
            // de la tabla: (Empresa, Nro_Documento = Nro_Pedido, Nro_Linea).
            $desde = '
                FROM Detalle_Pedido_Compra d
                JOIN Pedido_Compra p ON p.Id_Pedido_Compra = d.Id_Pedido_Compra
                JOIN (
                    SELECT Nro_Documento, Nro_Linea, Cantidad_Recibida,
                           ROW_NUMBER() OVER (PARTITION BY Nro_Documento, Nro_Linea
                                              ORDER BY Fecha_Registro DESC, Id DESC) AS rn
                    FROM BC_Pedido_Compra_Fill_Rate
                    WHERE Empresa = ?
                ) f ON f.Nro_Documento = p.Nro_Pedido AND f.Nro_Linea = d.Nro_Linea AND f.rn = 1
                WHERE p.Activo = 1
                  AND p.Id_Empresa = ?
                  AND (d.Cantidad_Recibida IS NULL
                       OR d.Cantidad_Recibida <> ROUND(ISNULL(f.Cantidad_Recibida, 0), 2))';

            $parametros = [$empresaBc, $empresa->Id_Empresa];

            $conteo = DB::selectOne(
                'SELECT COUNT(*) AS lineas, COUNT(DISTINCT p.Id_Pedido_Compra) AS pedidos '.$desde,
                $parametros
            );

            $lineas = (int) ($conteo->lineas ?? 0);
            $totalPedidos += (int) ($conteo->pedidos ?? 0);

            if ($lineas === 0 || $simular) {
                $totalLineas += $lineas;

                continue;
            }

            $totalLineas += DB::update(
                'UPDATE d SET d.Cantidad_Recibida = ROUND(ISNULL(f.Cantidad_Recibida, 0), 2) '.$desde,
                $parametros
            );
        }

        if ($simular) {
            $this->info("Simulación: cambiarían {$totalLineas} línea(s) de {$totalPedidos} pedido(s). No se escribió nada.");

            return self::SUCCESS;
        }

        Log::info('Actualización de cantidades recibidas completada', [
            'pedidos_actualizados' => $totalPedidos,
            'lineas_actualizadas' => $totalLineas,
        ]);

        $this->info("Se actualizaron {$totalLineas} línea(s) de {$totalPedidos} pedido(s).");

        return self::SUCCESS;
    }
}
