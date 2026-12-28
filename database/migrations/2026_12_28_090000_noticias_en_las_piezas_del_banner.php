<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Noticias (pedido del usuario, 28-dic-2026): una pestaña tipo revista con
 * las piezas del banner informativo, cada una con el contexto de una nota
 * de prensa. La ven todos los roles menos el Guardia.
 *
 * VA EN LA MISMA TABLA DEL BANNER Y NO EN UNA NUEVA. El pedido es que "ahí
 * estén todos estos banner": la noticia ES la pieza del banner con más
 * contexto. Con una tabla aparte, Sistemas tendría que subir la misma
 * imagen dos veces y mantener dos copias que se desincronizan.
 *
 * En_Noticias es independiente de Activo: Activo decide si la pieza sale en
 * el aviso al iniciar sesión; En_Noticias, si queda en la revista. Así un
 * comunicado viejo deja de saltar al entrar pero sigue consultable, que es
 * justamente para lo que sirve un archivo de noticias. Arranca en 1: las
 * piezas que ya existen entran a Noticias sin que nadie tenga que marcarlas.
 *
 * Noticia_Titulo y Noticia_Resumen son el titular y la bajada de la nota.
 * Van aparte del Titulo/Descripcion de la pieza porque esos se ven debajo
 * de la imagen en el aviso al iniciar sesión, y cambiarlos renueva la
 * versión del aviso (le vuelve a saltar a todos los que ya lo cerraron).
 * Vacíos, la revista usa los de la pieza.
 *
 * Noticia_Fecha es la fecha de publicación que se muestra. Si está vacía se
 * usa Fecha_Creacion (la de la subida), que para las piezas existentes es
 * la correcta.
 *
 * Idempotente (COL_LENGTH) por la copia nocturna a la .40 y para poder
 * repetirla sin error si se corta a la mitad.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->noExiste('En_Noticias')) {
            DB::statement('ALTER TABLE [Banner_Informativo] ADD [En_Noticias] BIT NOT NULL CONSTRAINT [DF_Banner_Informativo_En_Noticias] DEFAULT 1');
        }

        if ($this->noExiste('Noticia_Titulo')) {
            DB::statement('ALTER TABLE [Banner_Informativo] ADD [Noticia_Titulo] NVARCHAR(200) NULL');
        }

        if ($this->noExiste('Noticia_Resumen')) {
            DB::statement('ALTER TABLE [Banner_Informativo] ADD [Noticia_Resumen] NVARCHAR(500) NULL');
        }

        if ($this->noExiste('Noticia_Categoria')) {
            DB::statement('ALTER TABLE [Banner_Informativo] ADD [Noticia_Categoria] NVARCHAR(40) NULL');
        }

        if ($this->noExiste('Noticia_Texto')) {
            DB::statement('ALTER TABLE [Banner_Informativo] ADD [Noticia_Texto] NVARCHAR(4000) NULL');
        }

        if ($this->noExiste('Noticia_Fecha')) {
            DB::statement('ALTER TABLE [Banner_Informativo] ADD [Noticia_Fecha] DATE NULL');
        }
    }

    public function down(): void
    {
        if (! $this->noExiste('En_Noticias')) {
            DB::statement('ALTER TABLE [Banner_Informativo] DROP CONSTRAINT [DF_Banner_Informativo_En_Noticias]');
            DB::statement('ALTER TABLE [Banner_Informativo] DROP COLUMN [En_Noticias]');
        }

        foreach (['Noticia_Titulo', 'Noticia_Resumen', 'Noticia_Categoria', 'Noticia_Texto', 'Noticia_Fecha'] as $columna) {
            if (! $this->noExiste($columna)) {
                DB::statement("ALTER TABLE [Banner_Informativo] DROP COLUMN [{$columna}]");
            }
        }
    }

    private function noExiste(string $columna): bool
    {
        return DB::selectOne("SELECT COL_LENGTH('Banner_Informativo', ?) AS largo", [$columna])->largo === null;
    }
};
