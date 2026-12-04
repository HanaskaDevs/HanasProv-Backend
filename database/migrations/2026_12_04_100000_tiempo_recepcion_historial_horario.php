<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Historial_Horario_Proveedor.Tiempo_Recepcion (04-dic-2026, pedido del
 * usuario): el tiempo entre Recepción (primer producto registrado en
 * bodega) y Recibido (cierre), exacto, como hh:mm:ss.
 *
 * Ya existía Min_Descarga con esa misma diferencia, pero en minutos
 * TRUNCADOS: como muchas recepciones duran segundos en el sistema (el
 * operario cuenta primero y registra todo al final, ver
 * 2026-12-04-estudio-wms-tiempos), salía 0 y parecía que no había
 * diferencia. Min_Descarga se deja como está: puede haber reportes que la
 * usen.
 *
 * Se rellena lo que ya está guardado con las mismas horas de la tabla. El
 * job horarios-entrega:historial la mantiene desde ahí.
 *
 * La copia de la .102 necesita la misma columna:
 * copia-historial-a-102/06-102-tiempo-recepcion.sql (y el job de la .75,
 * 03-75-job-copia-nocturna-102.sql, actualizado).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::selectOne("SELECT COL_LENGTH('Historial_Horario_Proveedor', 'Tiempo_Recepcion') AS largo")->largo === null) {
            DB::statement('ALTER TABLE [Historial_Horario_Proveedor] ADD [Tiempo_Recepcion] TIME(0) NULL');
        }

        DB::statement("UPDATE [Historial_Horario_Proveedor]
            SET [Tiempo_Recepcion] = CASE
                WHEN [Hora_Recepcion] IS NOT NULL AND [Hora_Recibido] IS NOT NULL AND [Hora_Recibido] >= [Hora_Recepcion]
                THEN CAST(DATEADD(SECOND, DATEDIFF(SECOND, [Hora_Recepcion], [Hora_Recibido]), CAST('00:00:00' AS TIME(0))) AS TIME(0))
                ELSE NULL END");
    }

    public function down(): void
    {
        if (DB::selectOne("SELECT COL_LENGTH('Historial_Horario_Proveedor', 'Tiempo_Recepcion') AS largo")->largo !== null) {
            DB::statement('ALTER TABLE [Historial_Horario_Proveedor] DROP COLUMN [Tiempo_Recepcion]');
        }
    }
};
