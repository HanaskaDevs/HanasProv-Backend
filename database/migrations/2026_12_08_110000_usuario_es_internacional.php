<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Quién decide que un proveedor es INTERNACIONAL (08-dic-2026, pedido del
 * usuario): ya no el propio proveedor con una casilla al activar su cuenta o
 * en su ficha, sino el personal interno en Usuarios externos (alta y Editar).
 * Así un proveedor nacional no puede declararse extranjero para saltarse el
 * RUC de 13 dígitos.
 *
 * La marca va en la CUENTA (Usuario.Es_Internacional) porque la cuenta se
 * crea antes que la ficha: el Proveedor recién nace al activarse. Al activar
 * (y al dar acceso a otra empresa) se copia a Proveedor.Es_Internacional,
 * que es lo que usa la ficha; al cambiarla en Editar se actualizan los dos.
 *
 * Rellena la marca de las cuentas cuyos proveedores ya figuran como
 * internacionales (en producción no hay ninguno: la casilla del 04-dic no
 * llegó a desplegarse; en la .40 están los de prueba).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::selectOne("SELECT COL_LENGTH('Usuario', 'Es_Internacional') AS largo")->largo === null) {
            DB::statement('ALTER TABLE [Usuario] ADD [Es_Internacional] BIT NOT NULL CONSTRAINT [DF_Usuario_Es_Internacional] DEFAULT 0');
        }

        DB::statement('UPDATE u SET u.[Es_Internacional] = 1
            FROM [Usuario] u
            WHERE u.[Es_Internacional] = 0
              AND EXISTS (SELECT 1 FROM [Usuario_Proveedor] up
                            JOIN [Proveedor] p ON p.[Id_Proveedor] = up.[Id_Proveedor]
                           WHERE up.[Id_Usuario] = u.[Id_Usuario] AND p.[Es_Internacional] = 1)');
    }

    public function down(): void
    {
        if (DB::selectOne("SELECT COL_LENGTH('Usuario', 'Es_Internacional') AS largo")->largo !== null) {
            DB::statement('ALTER TABLE [Usuario] DROP CONSTRAINT [DF_Usuario_Es_Internacional]');
            DB::statement('ALTER TABLE [Usuario] DROP COLUMN [Es_Internacional]');
        }
    }
};
