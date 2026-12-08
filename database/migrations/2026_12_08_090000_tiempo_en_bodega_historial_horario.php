<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Historial_Horario_Proveedor.Tiempo_En_Bodega (08-dic-2026, pedido del
 * usuario): de la llegada del proveedor (Hora_Arribo, marca del Guardia) al
 * cierre de la orden en bodega (Hora_Recibido), exacto, como hh:mm:ss.
 *
 * Por qué hace falta además de Tiempo_Recepcion: la recepción empieza con el
 * primer producto registrado en bodega, y en la mitad de los pedidos eso se
 * hace al final, con la mercadería ya descargada y contada (estudios del 04 y
 * 08-dic: ninguna tabla de bodega guarda el inicio de la descarga). La llegada
 * y el cierre sí son dos hechos reales: entre ellos está todo el tiempo que el
 * proveedor pasa en bodega (espera + descarga + registro).
 *
 * Se rellena lo que ya está guardado con las horas de la tabla. El job
 * horarios-entrega:historial la mantiene desde ahí.
 *
 * La copia de la .102 necesita la misma columna:
 * copia-historial-a-102/06-102-tiempo-recepcion.sql (crea las dos columnas) y
 * 07-75-job-copia-tiempo-recepcion.sql (el job las copia).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::selectOne("SELECT COL_LENGTH('Historial_Horario_Proveedor', 'Tiempo_En_Bodega') AS largo")->largo === null) {
            DB::statement('ALTER TABLE [Historial_Horario_Proveedor] ADD [Tiempo_En_Bodega] TIME(0) NULL');
        }

        // Menos de 24 h: TIME no pasa de 23:59:59 (el servicio deja NULL igual).
        DB::statement("UPDATE [Historial_Horario_Proveedor]
            SET [Tiempo_En_Bodega] = CASE
                WHEN [Hora_Arribo] IS NOT NULL AND [Hora_Recibido] IS NOT NULL AND [Hora_Recibido] >= [Hora_Arribo]
                THEN CAST(DATEADD(SECOND, DATEDIFF(SECOND, [Hora_Arribo], [Hora_Recibido]), CAST('00:00:00' AS TIME(0))) AS TIME(0))
                ELSE NULL END");
    }

    public function down(): void
    {
        if (DB::selectOne("SELECT COL_LENGTH('Historial_Horario_Proveedor', 'Tiempo_En_Bodega') AS largo")->largo !== null) {
            DB::statement('ALTER TABLE [Historial_Horario_Proveedor] DROP COLUMN [Tiempo_En_Bodega]');
        }
    }
};
