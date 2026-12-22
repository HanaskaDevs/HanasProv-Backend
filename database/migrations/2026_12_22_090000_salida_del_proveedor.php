<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Salida del proveedor marcada por el Guardia (22-dic-2026, pedido del
 * usuario: "que el guardia también marque la salida de los proveedores").
 * Hasta hoy el portal solo conocía la salida PROGRAMADA del calendario
 * (llegada + permanencia); la hora real en que se iba el camión no se
 * registraba en ningún lado.
 *
 * - Horario_Entrega_Estado_Diario (donde ya vive el arribo):
 *     Hora_Salida_Real   DATETIME NULL: la marca del Guardia (hora del momento).
 *     Marcado_Salida_Por INT NULL con FK a Usuario, igual que Marcado_Arribo_Por:
 *                        quién la marcó.
 * - Historial_Horario_Proveedor (la tabla que se copia cada noche a la .102):
 *     Hora_Salida        TIME(0) NULL: copia de la marca, como Hora_Arribo.
 *     Tiempo_En_Planta   TIME(0) NULL: de la llegada a la salida (hh:mm:ss).
 *   Las dos van AL FINAL de la tabla (columnas 31 y 32). Antes no existía el
 *   dato: no hay nada que rellenar.
 *
 * Compatible con el código anterior: todo es NULL y nadie más escribe esas
 * columnas. Por eso va ANTES que el código.
 *
 * La copia de la .102 necesita las mismas columnas en el mismo orden:
 * copia-historial-a-102/08-102-salida.sql (en la .102) y
 * 09-75-job-copia-salida.sql (el job de la .75 las copia). Orden: 08 -> esta
 * migración -> 09. Sin el 09 la copia sigue funcionando y las columnas quedan
 * vacías en la .102.
 *
 * Idempotente (se puede correr de nuevo): cada paso mira si ya está hecho.
 */
return new class extends Migration
{
    private const FK_SALIDA = 'FK_HorarioEstadoDiario_UsuarioSalida';

    public function up(): void
    {
        if (! Schema::hasColumn('Horario_Entrega_Estado_Diario', 'Hora_Salida_Real')) {
            Schema::table('Horario_Entrega_Estado_Diario', function (Blueprint $table) {
                $table->dateTime('Hora_Salida_Real')->nullable();
            });
        }

        if (! Schema::hasColumn('Horario_Entrega_Estado_Diario', 'Marcado_Salida_Por')) {
            Schema::table('Horario_Entrega_Estado_Diario', function (Blueprint $table) {
                $table->unsignedInteger('Marcado_Salida_Por')->nullable();
            });
        }

        if (! $this->existeFk(self::FK_SALIDA)) {
            Schema::table('Horario_Entrega_Estado_Diario', function (Blueprint $table) {
                $table->foreign('Marcado_Salida_Por', self::FK_SALIDA)
                    ->references('Id_Usuario')->on('Usuario');
            });
        }

        foreach (['Hora_Salida', 'Tiempo_En_Planta'] as $columna) {
            if (DB::selectOne("SELECT COL_LENGTH('Historial_Horario_Proveedor', ?) AS largo", [$columna])->largo === null) {
                DB::statement("ALTER TABLE [Historial_Horario_Proveedor] ADD [{$columna}] TIME(0) NULL");
            }
        }
    }

    public function down(): void
    {
        foreach (['Tiempo_En_Planta', 'Hora_Salida'] as $columna) {
            if (DB::selectOne("SELECT COL_LENGTH('Historial_Horario_Proveedor', ?) AS largo", [$columna])->largo !== null) {
                DB::statement("ALTER TABLE [Historial_Horario_Proveedor] DROP COLUMN [{$columna}]");
            }
        }

        if ($this->existeFk(self::FK_SALIDA)) {
            Schema::table('Horario_Entrega_Estado_Diario', function (Blueprint $table) {
                $table->dropForeign(self::FK_SALIDA);
            });
        }

        foreach (['Marcado_Salida_Por', 'Hora_Salida_Real'] as $columna) {
            if (Schema::hasColumn('Horario_Entrega_Estado_Diario', $columna)) {
                Schema::table('Horario_Entrega_Estado_Diario', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }

    private function existeFk(string $nombre): bool
    {
        return DB::selectOne('SELECT COUNT(*) AS n FROM sys.foreign_keys WHERE name = ?', [$nombre])->n > 0;
    }
};
