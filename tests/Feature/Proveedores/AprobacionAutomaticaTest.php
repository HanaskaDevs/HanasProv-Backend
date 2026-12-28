<?php

namespace Tests\Feature\Proveedores;

use App\Modules\Documentos_Proveedor\Models\Archivo;
use App\Modules\Documentos_Proveedor\Models\DocumentoProveedor;
use App\Modules\Documentos_Proveedor\Models\TipoDocumento;
use App\Modules\Ficha_Productos\Models\Producto;
use App\Modules\Ficha_Productos\Models\UnidadPresentacion;
use App\Modules\Proveedores\Models\EstadoProveedor;
use App\Modules\Proveedores\Models\Proveedor;
use App\Modules\Documentos_Proveedor\Notifications\DocumentoRechazadoNotification;
use App\Modules\Proveedores\Notifications\ProveedorAprobadoNotification;
use App\Modules\Proveedores\Notifications\ProveedorRechazadoNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use App\Modules\Proveedores\Services\CalificacionProveedorService;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * El paso de Aspirante -> Aprobado es automático y depende de que se
 * cumplan LAS TRES condiciones a la vez: ficha aprobada, documentación
 * aprobada (todo lo cargado calificado y sin rechazos) y AL MENOS UN
 * producto aprobado. Se dispara como efecto secundario de calificar
 * cualquiera de las tres cosas, así que lo que importa es que ninguna
 * combinación parcial alcance para aprobar a alguien.
 */
class AprobacionAutomaticaTest extends TestCase
{
    private function documentoDe(Proveedor $proveedor, int $idUsuarioCarga): DocumentoProveedor
    {
        $tipo = TipoDocumento::where('Activo', 1)->firstOrFail();

        $archivo = Archivo::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Nombre_Original' => 'test.pdf',
            'Ruta_Almacenamiento' => 'tests/test.pdf',
            'Hash_Archivo' => hash('sha256', 'test'),
            'Tipo_Mime' => 'application/pdf',
            'Tamano_Bytes' => 1024,
            'Categoria_Archivo' => 'test',
            'Id_Usuario_Carga' => $idUsuarioCarga,
            'Fecha_Carga' => now(),
            'Activo' => 1,
        ]);

        return DocumentoProveedor::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Id_Tipo_Documento' => $tipo->Id_Tipo_Documento,
            'Id_Archivo' => $archivo->Id_Archivo,
            'Estado' => 'Vigente',
            'Activo' => 1,
            'Fecha_Creacion' => now(),
        ]);
    }

    private function productoDe(Proveedor $proveedor): Producto
    {
        return Producto::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Id_Unidad_Presentacion' => UnidadPresentacion::firstOrFail()->Id_Unidad_Presentacion,
            'Nombre_Producto' => 'PRODUCTO DE PRUEBA',
            'Activo' => 1,
            'Bloqueado' => 1,
            'Estado_Calificacion' => 'Pendiente',
            // Desde el 23-sep-2026 el producto pasa primero por Compras y
            // recién después llega a Calidad. Estos tests son sobre la
            // APROBACIÓN DEL PROVEEDOR, no sobre el circuito del producto,
            // así que arrancan en la etapa de Calidad -el paso de Compras
            // tiene sus propios tests en RevisionComprasProductoTest-.
            'Etapa_Aprobacion' => Producto::ETAPA_CALIDAD,
            'Fecha_Creacion' => now(),
        ]);
    }

    public function test_se_aprueba_solo_cuando_se_cumplen_las_tres_condiciones(): void
    {
        Notification::fake();

        $empresa = $this->crearEmpresa();
        $admin = $this->crearUsuarioInterno($empresa, 'Admin');
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);

        $documento = $this->documentoDe($proveedor, $admin->Id_Usuario);
        $producto = $this->productoDe($proveedor);
        // Sus demás obligatorios ya aprobados: acá se mira el orden de las
        // tres condiciones, no la lista de documentos (ver la prueba de los
        // obligatorios faltantes más abajo).
        $this->cargarObligatoriosAprobados($proveedor);

        $servicio = app(CalificacionProveedorService::class);

        // 1. Ficha aprobada -> todavía falta documentación y producto.
        $servicio->calificarFichaGeneral($admin, $empresa->Id_Empresa, $proveedor->Id_Proveedor, aprobado: true);
        $this->assertSame(
            EstadoProveedor::ASPIRANTE,
            (int) $proveedor->fresh()->Id_Estado_Proveedor,
            'Con solo la ficha aprobada no debería aprobarse.'
        );

        // 2. Documento aprobado -> todavía falta el producto.
        $servicio->calificarDocumento($admin, $empresa->Id_Empresa, $documento->Id_Documento_Proveedor, aprobado: true, observacion: null);
        $this->assertSame(
            EstadoProveedor::ASPIRANTE,
            (int) $proveedor->fresh()->Id_Estado_Proveedor,
            'Sin ningún producto aprobado no debería aprobarse.'
        );

        // 3. Producto aprobado -> ahora sí se cumplen las tres.
        $servicio->calificarProducto($admin, $empresa->Id_Empresa, $producto->Id_Producto, aprobado: true, observacion: null);

        $final = $proveedor->fresh();
        $this->assertSame(EstadoProveedor::APROBADO, (int) $final->Id_Estado_Proveedor);
        $this->assertNotNull($final->Fecha_Aprobacion, 'Al aprobar debe quedar registrada la fecha.');

        Notification::assertSentOnDemand(ProveedorAprobadoNotification::class);
    }

    public function test_un_documento_rechazado_impide_la_aprobacion(): void
    {
        Notification::fake();

        $empresa = $this->crearEmpresa();
        $admin = $this->crearUsuarioInterno($empresa, 'Admin');
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);

        $documento = $this->documentoDe($proveedor, $admin->Id_Usuario);
        $producto = $this->productoDe($proveedor);
        $this->cargarObligatoriosAprobados($proveedor);

        $servicio = app(CalificacionProveedorService::class);
        $servicio->calificarFichaGeneral($admin, $empresa->Id_Empresa, $proveedor->Id_Proveedor, aprobado: true);
        $servicio->calificarProducto($admin, $empresa->Id_Empresa, $producto->Id_Producto, aprobado: true, observacion: null);
        $servicio->calificarDocumento(
            $admin,
            $empresa->Id_Empresa,
            $documento->Id_Documento_Proveedor,
            aprobado: false,
            observacion: 'El documento está vencido.'
        );

        $final = $proveedor->fresh();
        $this->assertSame(EstadoProveedor::ASPIRANTE, (int) $final->Id_Estado_Proveedor);
        // Rechazar algo tiene que abrirle la corrección al proveedor.
        $this->assertTrue((bool) $final->Correcciones_Pendientes);
        // Desde el 14-dic-2026 el rechazo de un documento le avisa al
        // proveedor en el momento; el de "postulación rechazada" no sale.
        Notification::assertSentOnDemandTimes(DocumentoRechazadoNotification::class, 1);
        Notification::assertNotSentTo(new AnonymousNotifiable(), ProveedorRechazadoNotification::class);
        Notification::assertNotSentTo(new AnonymousNotifiable(), ProveedorAprobadoNotification::class);
    }

    /**
     * Rechazar campos de la ficha deja el estado general en 'Rechazado', y
     * eso por sí solo ya bloquea la aprobación.
     */
    public function test_una_ficha_con_campos_rechazados_no_aprueba(): void
    {
        Notification::fake();

        $empresa = $this->crearEmpresa();
        $admin = $this->crearUsuarioInterno($empresa, 'Admin');
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);

        $documento = $this->documentoDe($proveedor, $admin->Id_Usuario);
        $producto = $this->productoDe($proveedor);
        $this->cargarObligatoriosAprobados($proveedor);

        $servicio = app(CalificacionProveedorService::class);
        $servicio->calificarFichaGeneral(
            $admin,
            $empresa->Id_Empresa,
            $proveedor->Id_Proveedor,
            aprobado: false,
            camposRechazados: [['campo' => 'ruc', 'observacion' => 'El RUC no coincide con el SRI.']]
        );
        $servicio->calificarDocumento($admin, $empresa->Id_Empresa, $documento->Id_Documento_Proveedor, aprobado: true, observacion: null);
        $servicio->calificarProducto($admin, $empresa->Id_Empresa, $producto->Id_Producto, aprobado: true, observacion: null);

        $final = $proveedor->fresh(['calificacionesCampos']);
        $this->assertSame('Rechazado', $final->estadoGeneralCalificacionFicha());
        $this->assertSame(EstadoProveedor::ASPIRANTE, (int) $final->Id_Estado_Proveedor);
    }

    /**
     * Caso MUNDO GRAFIC (28-dic-2026): proveedor de solo Servicio (no se le
     * exige producto) con la ficha aprobada y lo que cargó aprobado, pero sin
     * todos sus documentos obligatorios. Antes quedaba aprobado; ahora espera
     * a tenerlos todos, y recién ahí se aprueba (sin producto).
     */
    public function test_sin_todos_los_obligatorios_no_se_aprueba_aunque_sea_de_servicios(): void
    {
        Notification::fake();

        $empresa = $this->crearEmpresa();
        $admin = $this->crearUsuarioInterno($empresa, 'Admin');
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);

        $idServicio = \App\Modules\Proveedores\Models\ClaseProveedor::where('Nombre_Clase', 'Servicio')->value('Id_Clase_Proveedor');
        $proveedor->clases()->attach($idServicio, ['Activo' => 1]);

        $documento = $this->documentoDe($proveedor, $admin->Id_Usuario);
        $servicio = app(CalificacionProveedorService::class);
        $servicio->calificarFichaGeneral($admin, $empresa->Id_Empresa, $proveedor->Id_Proveedor, aprobado: true);
        $servicio->calificarDocumento($admin, $empresa->Id_Empresa, $documento->Id_Documento_Proveedor, aprobado: true, observacion: null);

        $diagnostico = $servicio->diagnosticarCondicionesAprobado($proveedor->fresh());
        $this->assertNotSame([], $diagnostico['documentos_obligatorios_faltantes'], 'El catálogo debería tener más obligatorios que uno.');
        $this->assertFalse($diagnostico['documentacion_aprobada']);
        $this->assertSame(
            EstadoProveedor::ASPIRANTE,
            (int) $proveedor->fresh()->Id_Estado_Proveedor,
            'Con obligatorios sin cargar no debería aprobarse.'
        );
        Notification::assertNotSentTo(new AnonymousNotifiable(), ProveedorAprobadoNotification::class);

        // Carga y le aprueban el resto -> se aprueba, sin producto.
        $this->cargarObligatoriosAprobados($proveedor);
        $otro = DocumentoProveedor::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Id_Documento_Proveedor', '<>', $documento->Id_Documento_Proveedor)
            ->firstOrFail();
        $otro->forceFill(['Estado_Calificacion' => null, 'Calificado_Por' => null, 'Fecha_Calificacion' => null])->save();
        $servicio->calificarDocumento($admin, $empresa->Id_Empresa, $otro->Id_Documento_Proveedor, aprobado: true, observacion: null);

        $this->assertSame(EstadoProveedor::APROBADO, (int) $proveedor->fresh()->Id_Estado_Proveedor);
        Notification::assertSentOnDemand(ProveedorAprobadoNotification::class);
    }

    /** Un rol sin permiso no puede calificar, aunque tenga acceso a la empresa. */
    public function test_guardia_no_puede_calificar(): void
    {
        $empresa = $this->crearEmpresa();
        $guardia = $this->crearUsuarioInterno($empresa, 'Guardia');
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException::class);

        app(CalificacionProveedorService::class)
            ->calificarFichaGeneral($guardia, $empresa->Id_Empresa, $proveedor->Id_Proveedor, aprobado: true);
    }
}
