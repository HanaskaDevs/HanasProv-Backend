<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Identificación de proveedores INTERNACIONALES de 20 a 50 caracteres
 * (08-dic-2026, pedido del usuario tras probar la casilla: 20 se quedaba
 * corto). Amplía la columna Ruc de Proveedor e Historial_Horario_Proveedor
 * a VARCHAR(50) (App\Shared\IdentificacionProveedor::LARGO_MAXIMO_INTERNACIONAL).
 *
 * Migración aparte y no un cambio a la del 04-dic porque esa ya está
 * aplicada en la .40: editarla dejaría la .40 en 20.
 *
 * Igual que la del 04-dic: el índice único filtrado UQ_Proveedor_Empresa_Ruc
 * y las estadísticas automáticas sobre Ruc bloquean el ALTER COLUMN, así que
 * se sueltan y el índice se vuelve a crear igual que antes.
 *
 * La copia del historial en la .102 también hay que ampliarla:
 * copia-historial-a-102/05-102-ruc-50.sql (antes o junto con esta).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->cambiarLargoRuc(50);
    }

    public function down(): void
    {
        $largos = DB::selectOne('SELECT
            (SELECT COUNT(*) FROM [Proveedor] WHERE LEN([Ruc]) > 20) AS proveedores,
            (SELECT COUNT(*) FROM [Historial_Horario_Proveedor] WHERE LEN([Ruc]) > 20) AS historial');

        if ((int) $largos->proveedores > 0 || (int) $largos->historial > 0) {
            throw new RuntimeException('No se puede volver a VARCHAR(20): hay identificaciones de más de 20 caracteres.');
        }

        $this->cambiarLargoRuc(20);
    }

    private function cambiarLargoRuc(int $largo): void
    {
        DB::statement('DROP INDEX IF EXISTS [UQ_Proveedor_Empresa_Ruc] ON [Proveedor]');

        foreach (['Proveedor', 'Historial_Horario_Proveedor'] as $tabla) {
            $this->borrarEstadisticasAutomaticas($tabla, 'Ruc');
            DB::statement("ALTER TABLE [{$tabla}] ALTER COLUMN [Ruc] VARCHAR({$largo}) NULL");
        }

        DB::statement('CREATE UNIQUE INDEX [UQ_Proveedor_Empresa_Ruc] ON [Proveedor] ([Id_Empresa], [Ruc]) WHERE [Ruc] IS NOT NULL');
    }

    private function borrarEstadisticasAutomaticas(string $tabla, string $columna): void
    {
        $estadisticas = DB::select(
            'SELECT s.name FROM sys.stats s
               JOIN sys.stats_columns sc ON sc.object_id = s.object_id AND sc.stats_id = s.stats_id
               JOIN sys.columns c ON c.object_id = sc.object_id AND c.column_id = sc.column_id
              WHERE s.object_id = OBJECT_ID(?) AND c.name = ? AND s.auto_created = 1',
            [$tabla, $columna]
        );

        foreach ($estadisticas as $e) {
            DB::statement("DROP STATISTICS [{$tabla}].[{$e->name}]");
        }
    }
};
