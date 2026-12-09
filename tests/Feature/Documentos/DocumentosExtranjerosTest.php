<?php

namespace Tests\Feature\Documentos;

use App\Modules\Documentos_Proveedor\Services\DocumentoProveedorService;
use Tests\TestCase;

/**
 * Documentación del proveedor INTERNACIONAL (09-dic-2026, decisión del
 * usuario: "todo opcional únicamente para extranjeros, las cuentas
 * bancarias también"). Al nacional se le sigue exigiendo todo.
 *
 * No necesita migraciones nuevas (usa Proveedor.Es_Internacional, del 04-dic).
 */
class DocumentosExtranjerosTest extends TestCase
{
    public function test_el_internacional_ve_todo_opcional_y_sin_panel_de_cuenta(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario] = $this->crearProveedorConUsuario($empresa, ['Ciudad' => 'Exterior', 'Es_Internacional' => true]);

        $documentos = $this->getJson('/api/mi-documentos', $this->cabecerasComo($usuario, $empresa))
            ->assertOk()
            ->json('documentos');

        $this->assertNotEmpty($documentos);
        foreach ($documentos as $documento) {
            $this->assertFalse($documento['obligatorio'], $documento['nombre_documento']);
            $this->assertFalse($documento['requiere_datos_bancarios'], $documento['nombre_documento']);
        }
    }

    public function test_el_internacional_registra_su_documentacion_sin_documentos_ni_cuenta(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa, ['Ciudad' => 'Exterior', 'Es_Internacional' => true]);

        $this->postJson('/api/mi-documentos/registrar', [], $this->cabecerasComo($usuario, $empresa))
            ->assertSuccessful();

        $this->assertNotNull($proveedor->fresh()->Fecha_Registro_Documentacion);
    }

    public function test_al_internacional_no_le_falta_nada_en_los_avisos(): void
    {
        $empresa = $this->crearEmpresa();
        [, $proveedor] = $this->crearProveedorConUsuario($empresa, ['Ciudad' => 'Exterior', 'Es_Internacional' => true]);

        $servicio = app(DocumentoProveedorService::class);

        $this->assertTrue($servicio->tiposObligatoriosAplicables($proveedor)->isEmpty());
        $this->assertSame([], $servicio->pendientesDeDocumentacion($proveedor)['faltantes']);
    }

    public function test_al_nacional_se_le_sigue_exigiendo_todo(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa, ['Ciudad' => 'Guayaquil']);

        $documentos = collect($this->getJson('/api/mi-documentos', $this->cabecerasComo($usuario, $empresa))
            ->assertOk()
            ->json('documentos'));

        $this->assertTrue($documentos->contains('obligatorio', true));
        $this->assertTrue($documentos->contains('requiere_datos_bancarios', true));

        $this->postJson('/api/mi-documentos/registrar', [], $this->cabecerasComo($usuario, $empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('documentacion');

        $this->assertNull($proveedor->fresh()->Fecha_Registro_Documentacion);
        $this->assertNotEmpty(app(DocumentoProveedorService::class)->pendientesDeDocumentacion($proveedor)['faltantes']);
    }
}
