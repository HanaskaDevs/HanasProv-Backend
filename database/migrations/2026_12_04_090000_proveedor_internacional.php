<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Proveedores INTERNACIONALES (04-dic-2026, pedido del usuario): los de
 * importaciones no tienen RUC ecuatoriano de 13 dígitos sino un número de
 * identificación de su país, con letras o de otra longitud (Brasil 14, China
 * 18...). Se marcan con Proveedor.Es_Internacional y su identificación va en
 * la misma columna Ruc, que pasa de 13 a 20 caracteres
 * (App\Shared\IdentificacionProveedor::LARGO_MAXIMO_INTERNACIONAL).
 *
 * Los nacionales no cambian: siguen exigiendo 13 dígitos (lo validan los
 * requests, no la columna).
 *
 * El índice único filtrado UQ_Proveedor_Empresa_Ruc usa la columna, así que
 * hay que soltarlo para ampliarla y volver a crearlo igual que antes. Las
 * estadísticas automáticas (_WA_Sys_...) sobre Ruc también bloquean el
 * ALTER COLUMN, por eso se borran (SQL Server las vuelve a crear solo).
 *
 * Historial_Horario_Proveedor.Ruc se amplía igual: copia el RUC del
 * proveedor en cada cita. OJO: la copia de esa tabla en la .102
 * (copia-historial-a-102) también es VARCHAR(13); hay que ampliarla con
 * copia-historial-a-102/05-102-ruc-50.sql (08-dic: VARCHAR(50), ver la
 * migración 2026_12_08_100000_identificacion_internacional_50) o el MERGE nocturno fallará el
 * día que un proveedor con identificación de más de 13 caracteres tenga
 * una cita.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->existeColumna('Proveedor', 'Es_Internacional')) {
            DB::statement('ALTER TABLE [Proveedor] ADD [Es_Internacional] BIT NOT NULL CONSTRAINT [DF_Proveedor_Es_Internacional] DEFAULT 0');
        }

        $this->cambiarLargoRuc(20);
    }

    public function down(): void
    {
        // Volver a 13 solo es posible si nadie guardó una identificación más larga.
        $largos = DB::selectOne('SELECT
            (SELECT COUNT(*) FROM [Proveedor] WHERE LEN([Ruc]) > 13) AS proveedores,
            (SELECT COUNT(*) FROM [Historial_Horario_Proveedor] WHERE LEN([Ruc]) > 13) AS historial');

        if ((int) $largos->proveedores > 0 || (int) $largos->historial > 0) {
            throw new RuntimeException('No se puede volver a VARCHAR(13): hay identificaciones de más de 13 caracteres.');
        }

        $this->cambiarLargoRuc(13);

        if ($this->existeColumna('Proveedor', 'Es_Internacional')) {
            DB::statement('ALTER TABLE [Proveedor] DROP CONSTRAINT [DF_Proveedor_Es_Internacional]');
            DB::statement('ALTER TABLE [Proveedor] DROP COLUMN [Es_Internacional]');
        }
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

    private function existeColumna(string $tabla, string $columna): bool
    {
        return DB::selectOne('SELECT COL_LENGTH(?, ?) AS largo', [$tabla, $columna])->largo !== null;
    }
};
