<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Aprobación de arribos tardíos por Bodega (18-dic-2026, pedido del usuario).
 *
 * 1. Solicitud_Aprobacion_Arribo.Clasificaciones: las clasificaciones de los
 *    turnos que cubre la solicitud (el bloque de turnos seguidos), separadas
 *    por coma. Se guardan al crearla porque deciden A QUIÉN le llega y quién
 *    puede resolverla, y el calendario cambia cada día desde BC. Las
 *    solicitudes viejas quedan en NULL: se usa la del turno.
 *
 * 2. Delegacion_Aprobacion_Arribo: un aprobador de Bodega deja sus
 *    aprobaciones a otra persona (un supervisor) entre dos fechas, por ejemplo
 *    su día libre. Nunca se borra: anularla deja Fecha_Anulacion.
 *
 * Sin FK a Empresa a propósito: así no hay que sumarla a los guiones de
 * borrado de empresas y proveedores (solo une usuarios internos).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::selectOne("SELECT COL_LENGTH('Solicitud_Aprobacion_Arribo', 'Clasificaciones') AS largo")->largo === null) {
            DB::statement('ALTER TABLE [Solicitud_Aprobacion_Arribo] ADD [Clasificaciones] NVARCHAR(100) NULL');
        }

        if (DB::selectOne("SELECT OBJECT_ID('Delegacion_Aprobacion_Arribo', 'U') AS id")->id === null) {
            DB::statement('CREATE TABLE [Delegacion_Aprobacion_Arribo] (
                [Id_Delegacion_Aprobacion_Arribo] BIGINT IDENTITY(1,1) NOT NULL
                    CONSTRAINT [PK_Delegacion_Aprobacion_Arribo] PRIMARY KEY,
                [Id_Empresa]           INT      NOT NULL,
                [Id_Usuario_Titular]   INT      NOT NULL,
                [Id_Usuario_Delegado]  INT      NOT NULL,
                [Fecha_Desde]          DATE     NOT NULL,
                [Fecha_Hasta]          DATE     NOT NULL,
                [Creado_Por]           INT      NOT NULL,
                [Fecha_Creacion]       DATETIME NOT NULL,
                [Anulado_Por]          INT      NULL,
                [Fecha_Anulacion]      DATETIME NULL,
                CONSTRAINT [FK_DelegacionArribo_Titular]  FOREIGN KEY ([Id_Usuario_Titular])  REFERENCES [Usuario]([Id_Usuario]),
                CONSTRAINT [FK_DelegacionArribo_Delegado] FOREIGN KEY ([Id_Usuario_Delegado]) REFERENCES [Usuario]([Id_Usuario]),
                CONSTRAINT [FK_DelegacionArribo_Creado]   FOREIGN KEY ([Creado_Por])          REFERENCES [Usuario]([Id_Usuario]),
                CONSTRAINT [FK_DelegacionArribo_Anulado]  FOREIGN KEY ([Anulado_Por])         REFERENCES [Usuario]([Id_Usuario]),
                CONSTRAINT [CK_DelegacionArribo_Fechas] CHECK ([Fecha_Hasta] >= [Fecha_Desde])
            )');

            DB::statement('CREATE INDEX [IX_DelegacionArribo_Empresa_Fechas]
                ON [Delegacion_Aprobacion_Arribo] ([Id_Empresa], [Fecha_Hasta], [Fecha_Desde])');
        }
    }

    public function down(): void
    {
        DB::statement("IF OBJECT_ID('Delegacion_Aprobacion_Arribo', 'U') IS NOT NULL DROP TABLE [Delegacion_Aprobacion_Arribo]");

        if (DB::selectOne("SELECT COL_LENGTH('Solicitud_Aprobacion_Arribo', 'Clasificaciones') AS largo")->largo !== null) {
            DB::statement('ALTER TABLE [Solicitud_Aprobacion_Arribo] DROP COLUMN [Clasificaciones]');
        }
    }
};
