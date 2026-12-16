<?php

namespace Tests\Feature\Productos;

use App\Modules\Auth\Models\Usuario;
use App\Modules\Documentos_Proveedor\Models\Archivo;
use App\Modules\Ficha_Productos\Models\DocumentoProducto;
use App\Modules\Ficha_Productos\Models\Producto;
use App\Modules\Ficha_Productos\Models\TipoDocumentoProducto;
use App\Modules\Ficha_Productos\Models\UnidadPresentacion;
use App\Modules\Proveedores\Models\Proveedor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * "Registrar corrección" de un producto rechazado (16-dic-2026).
 *
 * El caso que originó estas pruebas: Catálogo rechazó MARACUYA 1 KG con
 * "El costo no es correcto, el costo es $1.25". El proveedor corrigió el
 * precio y, al registrar la corrección, el portal le contestó "Todavía no
 * reemplazaste ningún documento". No había nada que reemplazar: el rechazo
 * era por un dato. Lo que se protege acá es que corregir LOS DATOS también
 * cuente como corrección, sin abrir la puerta a reenviar un producto que
 * nadie tocó.
 */
class CorreccionProductoRechazadoTest extends TestCase
{
    /** Producto rechazado ayer por Compras, con sus documentos obligatorios cargados hace un mes. */
    private function productoRechazado(Proveedor $proveedor, Usuario $usuario, Usuario $revisor): Producto
    {
        $unidad = UnidadPresentacion::where('Nombre_Unidad', 'Kilogramo')->first()
            ?? UnidadPresentacion::firstOrFail();

        $producto = Producto::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Id_Unidad_Presentacion' => $unidad->Id_Unidad_Presentacion,
            'Nombre_Producto' => 'MARACUYA DE PRUEBA 1 KG',
            'Clasificacion' => Producto::FRUVER,
            'Precio' => 1.50,
            'Activo' => 1,
            'Bloqueado' => 1,
            'Estado_Calificacion' => 'Rechazado',
            'Etapa_Aprobacion' => Producto::ETAPA_COMPRAS,
            'Comentario_Calificacion' => 'El costo no es correcto, el costo es $1.25',
            'Calificado_Por' => $revisor->Id_Usuario,
            'Fecha_Calificacion' => now()->subDay(),
            'Fecha_Creacion' => now()->subMonth(),
        ]);

        foreach (TipoDocumentoProducto::where('Activo', 1)->get() as $tipo) {
            if ($tipo->esObligatorioPara($producto->Clasificacion)) {
                $this->documento($producto, $tipo, $usuario, now()->subMonth());
            }
        }

        // El rechazo deja al proveedor con correcciones por confirmar: es
        // lo que le permite editar un producto que sigue bloqueado.
        $proveedor->forceFill(['Correcciones_Pendientes_Productos' => true])->save();

        return $producto;
    }

    private function documento(Producto $producto, TipoDocumentoProducto $tipo, Usuario $usuario, Carbon $cargado): DocumentoProducto
    {
        $archivo = Archivo::create([
            'Id_Proveedor' => $producto->Id_Proveedor,
            'Nombre_Original' => "{$tipo->Codigo_Archivo}.pdf",
            'Ruta_Almacenamiento' => "tests/{$tipo->Codigo_Archivo}-{$producto->Id_Producto}-{$cargado->timestamp}.pdf",
            'Hash_Archivo' => hash('sha256', $tipo->Codigo_Archivo.$producto->Id_Producto.$cargado->timestamp),
            'Tipo_Mime' => 'application/pdf',
            'Tamano_Bytes' => 2048,
            'Categoria_Archivo' => 'test',
            'Id_Usuario_Carga' => $usuario->Id_Usuario,
            'Fecha_Carga' => $cargado,
            'Activo' => 1,
        ]);

        return DocumentoProducto::create([
            'Id_Producto' => $producto->Id_Producto,
            'Id_Tipo_Documento_Producto' => $tipo->Id_Tipo_Documento_Producto,
            'Id_Archivo' => $archivo->Id_Archivo,
            'Fecha_Caducidad' => $tipo->Requiere_Fecha_Caducidad ? now()->addYear()->toDateString() : null,
            'Activo' => 1,
            'Creado_Por' => $usuario->Id_Usuario,
            'Fecha_Creacion' => $cargado,
        ]);
    }

    public function test_sin_corregir_nada_no_se_puede_reenviar(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $compras = $this->crearUsuarioInterno($empresa, 'Compras');
        $producto = $this->productoRechazado($proveedor, $usuario, $compras);

        $respuesta = $this->postJson(
            "/api/mis-productos/{$producto->Id_Producto}/confirmar-correccion",
            [],
            $this->cabecerasComo($usuario, $empresa)
        );

        $respuesta->assertStatus(422)->assertJsonValidationErrors('producto');
        // El mensaje ya no habla solo de documentos: dice qué se puede corregir.
        $this->assertStringContainsString('Editar', $respuesta->json('errors.producto.0'));
        $this->assertSame('Rechazado', $producto->fresh()->Estado_Calificacion);
    }

    public function test_corregir_el_precio_alcanza_para_reenviar_sin_tocar_documentos(): void
    {
        Mail::fake();

        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $compras = $this->crearUsuarioInterno($empresa, 'Compras');
        $producto = $this->productoRechazado($proveedor, $usuario, $compras);
        $cabeceras = $this->cabecerasComo($usuario, $empresa);

        // El proveedor corrige lo que le pidieron: el precio.
        $this->putJson("/api/mis-productos/{$producto->Id_Producto}", [
            'nombre_producto' => $producto->Nombre_Producto,
            'clasificacion' => Producto::FRUVER,
            'id_unidad_presentacion' => $producto->Id_Unidad_Presentacion,
            'precio' => 1.25,
        ], $cabeceras)->assertOk();

        // Editar NO lo reenvía: sigue rechazado hasta que confirme.
        $this->assertSame('Rechazado', $producto->fresh()->Estado_Calificacion);

        $this->postJson("/api/mis-productos/{$producto->Id_Producto}/confirmar-correccion", [], $cabeceras)
            ->assertOk();

        $actualizado = $producto->fresh();

        $this->assertSame('Pendiente', $actualizado->Estado_Calificacion);
        $this->assertEquals(1.25, (float) $actualizado->Precio);
        // Vuelve a quien lo rechazó, no se salta el paso de Compras.
        $this->assertSame(Producto::ETAPA_COMPRAS, $actualizado->Etapa_Aprobacion);
        $this->assertTrue((bool) $actualizado->Bloqueado);
        $this->assertNull($actualizado->Comentario_Calificacion);
        // Era su único producto rechazado: ya no le quedan correcciones.
        $this->assertFalse((bool) $proveedor->fresh()->Correcciones_Pendientes_Productos);
    }

    public function test_reemplazar_un_documento_sigue_alcanzando_como_antes(): void
    {
        Mail::fake();

        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $compras = $this->crearUsuarioInterno($empresa, 'Compras');
        $producto = $this->productoRechazado($proveedor, $usuario, $compras);

        // Un documento cargado después del rechazo, sin editar ningún dato.
        $tipo = TipoDocumentoProducto::where('Activo', 1)->get()
            ->first(fn (TipoDocumentoProducto $t) => $t->esObligatorioPara($producto->Clasificacion));
        $this->documento($producto, $tipo, $usuario, now());

        $this->postJson(
            "/api/mis-productos/{$producto->Id_Producto}/confirmar-correccion",
            [],
            $this->cabecerasComo($usuario, $empresa)
        )->assertOk();

        $this->assertSame('Pendiente', $producto->fresh()->Estado_Calificacion);
    }
}
