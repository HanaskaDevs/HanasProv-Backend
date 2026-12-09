<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Teléfonos de contacto de proveedores INTERNACIONALES (09-dic-2026).
 *
 * Telefono_Representante, Telefono_Contacto_Venta y Telefono_Contacto_Calidad
 * eran NVARCHAR(10): un número de afuera lleva el código de país (un celular
 * de EE. UU. son 11 dígitos) y no cabía. Pasan a NVARCHAR(20), el mismo largo
 * que Proveedor.Telefono. El tope real lo ponen las validaciones: 10 dígitos
 * para el nacional y 15 para el internacional (GuardarSeccion1Request,
 * GuardarContactosRequest y utils/telefono.ts del frontend).
 *
 * Compatible con el código anterior: solo agranda columnas.
 */
return new class extends Migration
{
    private const COLUMNAS = ['Telefono_Representante', 'Telefono_Contacto_Venta', 'Telefono_Contacto_Calidad'];

    public function up(): void
    {
        $this->cambiarLargo(20);
    }

    public function down(): void
    {
        foreach (self::COLUMNAS as $columna) {
            $largos = (int) DB::selectOne("SELECT COUNT(*) AS n FROM [Proveedor] WHERE LEN([{$columna}]) > 10")->n;
            if ($largos > 0) {
                throw new RuntimeException("No se puede volver a NVARCHAR(10): {$columna} tiene números de más de 10 caracteres.");
            }
        }

        $this->cambiarLargo(10);
    }

    private function cambiarLargo(int $largo): void
    {
        foreach (self::COLUMNAS as $columna) {
            // Las estadísticas automáticas sobre la columna bloquean el
            // ALTER COLUMN (pasó con Ruc el 04-dic): se sueltan antes.
            $estadisticas = DB::select(
                'SELECT s.name FROM sys.stats s
                   JOIN sys.stats_columns sc ON sc.object_id = s.object_id AND sc.stats_id = s.stats_id
                   JOIN sys.columns c ON c.object_id = sc.object_id AND c.column_id = sc.column_id
                  WHERE s.object_id = OBJECT_ID(?) AND c.name = ? AND s.auto_created = 1',
                ['Proveedor', $columna]
            );
            foreach ($estadisticas as $estadistica) {
                DB::statement("DROP STATISTICS [Proveedor].[{$estadistica->name}]");
            }

            DB::statement("ALTER TABLE [Proveedor] ALTER COLUMN [{$columna}] NVARCHAR({$largo}) NULL");
        }
    }
};
