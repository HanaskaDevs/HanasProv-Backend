<?php

namespace Tests\Feature\CentroAprobacion;

use App\Models\Empresa;
use App\Modules\Auth\Models\Usuario;
use App\Modules\Documentos_Proveedor\Models\Archivo;
use App\Modules\Documentos_Proveedor\Models\DocumentoProveedor;
use App\Modules\Documentos_Proveedor\Models\TipoDocumento;
use App\Modules\Ficha_Productos\Models\Producto;
use App\Modules\Ficha_Productos\Models\UnidadPresentacion;
use App\Modules\Proveedores\Models\EstadoProveedor;
use App\Modules\Proveedores\Models\Proveedor;
use App\Modules\Proveedores\Notifications\ProveedorAprobadoNotification;
use App\Modules\Proveedores\Services\CalificacionProveedorService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * El centro de aprobación NO tiene reglas propias de calificación: muestra
 * la cola y aprueba por lote usando las reglas de siempre. Lo que se prueba
 * acá es justo eso: que el orden y los "le falta X" sean ciertos, que el
 * lote apruebe lo que se puede y explique lo que no, y que nada de esto
 * abra una puerta que la pantalla de siempre tiene cerrada.
 *
 * Cada prueba crea su propia empresa, así que las colas que ve son solo las
 * suyas aunque corra contra la base compartida.
 */
class CentroAprobacionTest extends TestCase
{
    private Empresa $empresa;

    private Usuario $calidad;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->empresa = $this->crearEmpresa();
        $this->calidad = $this->crearUsuarioInterno($this->empresa, 'Calidad');
    }

    // ------------------------------------------------------------------
    // Armado de casos
    // ------------------------------------------------------------------

    private function proveedor(array $extra = []): Proveedor
    {
        [, $proveedor] = $this->crearProveedorConUsuario($this->empresa, $extra);

        return $proveedor;
    }

    /** Ficha completa (100 %) y documentación ya registrada. */
    private function proveedorListoParaRevisar(array $extra = []): Proveedor
    {
        return $this->proveedor([
            'Porcentaje_Completado_Ficha' => 100,
            'Fecha_Registro_Documentacion' => now()->subDays(3),
            ...$extra,
        ]);
    }

    private function documento(Proveedor $proveedor, string $codigo = 'RUC', array $extra = [], ?Carbon $cargado = null): DocumentoProveedor
    {
        $tipo = TipoDocumento::where('Codigo_Archivo', $codigo)->firstOrFail();

        $archivo = Archivo::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Nombre_Original' => "{$codigo}.pdf",
            'Ruta_Almacenamiento' => "tests/{$codigo}-{$proveedor->Id_Proveedor}.pdf",
            'Hash_Archivo' => hash('sha256', $codigo.$proveedor->Id_Proveedor),
            'Tipo_Mime' => 'application/pdf',
            'Tamano_Bytes' => 2048,
            'Categoria_Archivo' => 'test',
            'Id_Usuario_Carga' => $this->calidad->Id_Usuario,
            'Fecha_Carga' => $cargado ?? now(),
            'Activo' => 1,
        ]);

        return DocumentoProveedor::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Id_Tipo_Documento' => $tipo->Id_Tipo_Documento,
            'Id_Archivo' => $archivo->Id_Archivo,
            'Estado' => 'Vigente',
            'Activo' => 1,
            'Fecha_Creacion' => $cargado ?? now(),
            ...$extra,
        ]);
    }

    private function producto(Proveedor $proveedor, string $etapa = Producto::ETAPA_CALIDAD, string $estado = 'Pendiente'): Producto
    {
        return Producto::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Id_Unidad_Presentacion' => UnidadPresentacion::firstOrFail()->Id_Unidad_Presentacion,
            'Nombre_Producto' => 'PRODUCTO DE PRUEBA',
            'Activo' => 1,
            'Bloqueado' => 1,
            'Estado_Calificacion' => $estado,
            'Etapa_Aprobacion' => $etapa,
            'Fecha_Creacion' => now(),
        ]);
    }

    private function fichaAprobada(Proveedor $proveedor): void
    {
        $this->habilitarParaRecepcion($proveedor, ficha: true, producto: false);
    }

    private function como(Usuario $usuario): array
    {
        return $this->cabecerasComo($usuario, $this->empresa);
    }

    // ------------------------------------------------------------------
    // Quién entra
    // ------------------------------------------------------------------

    public function test_el_proveedor_y_los_roles_que_no_califican_no_entran(): void
    {
        [$usuarioProveedor] = $this->crearProveedorConUsuario($this->empresa);
        $guardia = $this->crearUsuarioInterno($this->empresa, 'Guardia');
        $bodega = $this->crearUsuarioInterno($this->empresa, 'Bodega');

        foreach ([$usuarioProveedor, $guardia, $bodega] as $usuario) {
            foreach (['panorama', 'documentos', 'productos', 'fichas'] as $ruta) {
                $this->getJson("/api/centro-aprobacion/{$ruta}", $this->como($usuario))->assertForbidden();
            }

            $this->postJson('/api/centro-aprobacion/documentos/aprobar', ['ids' => [1]], $this->como($usuario))->assertForbidden();
            $this->postJson('/api/centro-aprobacion/productos/aprobar', ['ids' => [1]], $this->como($usuario))->assertForbidden();
        }
    }

    public function test_sin_sesion_responde_401(): void
    {
        $this->getJson('/api/centro-aprobacion/panorama')->assertUnauthorized();
        $this->postJson('/api/centro-aprobacion/documentos/aprobar', ['ids' => [1]])->assertUnauthorized();
    }

    public function test_compras_ve_el_panorama_y_las_fichas_pero_no_califica_documentos_ni_productos(): void
    {
        $compras = $this->crearUsuarioInterno($this->empresa, 'Compras');
        $proveedor = $this->proveedorListoParaRevisar();
        $documento = $this->documento($proveedor);
        $producto = $this->producto($proveedor);

        $this->getJson('/api/centro-aprobacion/panorama', $this->como($compras))
            ->assertOk()
            ->assertJsonPath('permisos', ['fichas' => true, 'documentos' => false, 'productos' => false]);

        $this->getJson('/api/centro-aprobacion/fichas', $this->como($compras))
            ->assertOk()
            ->assertJsonPath('fichas.0.id_proveedor', $proveedor->Id_Proveedor);

        $this->getJson('/api/centro-aprobacion/documentos', $this->como($compras))->assertForbidden();
        $this->getJson('/api/centro-aprobacion/productos', $this->como($compras))->assertForbidden();

        $this->postJson('/api/centro-aprobacion/documentos/aprobar', ['ids' => [$documento->Id_Documento_Proveedor]], $this->como($compras))
            ->assertForbidden();
        $this->postJson('/api/centro-aprobacion/productos/aprobar', ['ids' => [$producto->Id_Producto]], $this->como($compras))
            ->assertForbidden();

        $this->assertNull($documento->fresh()->Estado_Calificacion);
        $this->assertSame('Pendiente', $producto->fresh()->Estado_Calificacion);
    }

    // ------------------------------------------------------------------
    // Panorama y prioridad
    // ------------------------------------------------------------------

    public function test_el_panorama_pone_primero_al_que_menos_le_falta_para_quedar_aprobado(): void
    {
        // A: ficha y producto listos, le falta UN documento.
        $a = $this->proveedorListoParaRevisar();
        $this->fichaAprobada($a);
        $this->producto($a, estado: 'Aprobado');
        $this->documento($a);

        // B: todo está en la cola (ficha + 2 documentos + 1 producto).
        $b = $this->proveedorListoParaRevisar();
        $this->documento($b, 'RUC');
        $this->documento($b, 'IESS');
        $this->producto($b);
        $this->producto($b);

        // C: su producto todavía espera la primera revisión.
        $c = $this->proveedorListoParaRevisar();
        $this->fichaAprobada($c);
        $this->documento($c);
        $this->producto($c, Producto::ETAPA_COMPRAS);

        // D: no terminó la ficha. Depende de él.
        $d = $this->proveedor(['Porcentaje_Completado_Ficha' => 40]);

        // E: cargó documentos pero no los registró. También depende de él.
        $e = $this->proveedor(['Porcentaje_Completado_Ficha' => 100]);
        $this->fichaAprobada($e);
        $this->documento($e);
        $this->producto($e, estado: 'Aprobado');

        $respuesta = $this->getJson('/api/centro-aprobacion/panorama', $this->como($this->calidad))->assertOk();

        $porId = collect($respuesta->json('proveedores'))->keyBy('id_proveedor');
        $orden = collect($respuesta->json('proveedores'))->pluck('id_proveedor')->all();

        $this->assertSame(
            [$a->Id_Proveedor, $b->Id_Proveedor, $c->Id_Proveedor],
            array_slice($orden, 0, 3),
            'Primero los que se pueden aprobar hoy (el que menos revisiones necesita), después el que espera la primera revisión.'
        );

        $this->assertSame('revision', $porId[$a->Id_Proveedor]['turno']);
        $this->assertSame(1, $porId[$a->Id_Proveedor]['revisiones_para_aprobar']);
        $this->assertSame(['Revisar 1 documento'], $porId[$a->Id_Proveedor]['falta_revision']);

        // B: 1 ficha + 2 documentos + 1 producto. Con UN producto alcanza,
        // aunque tenga dos esperando.
        $this->assertSame('revision', $porId[$b->Id_Proveedor]['turno']);
        $this->assertSame(4, $porId[$b->Id_Proveedor]['revisiones_para_aprobar']);

        $this->assertSame('compras', $porId[$c->Id_Proveedor]['turno']);
        $this->assertNull($porId[$c->Id_Proveedor]['revisiones_para_aprobar']);

        $this->assertSame('proveedor', $porId[$d->Id_Proveedor]['turno']);
        $this->assertSame('incompleta', $porId[$d->Id_Proveedor]['pasos']['ficha']);

        $this->assertSame('proveedor', $porId[$e->Id_Proveedor]['turno']);
        $this->assertSame('sin_registrar', $porId[$e->Id_Proveedor]['pasos']['documentos']);
        $this->assertSame(['Registrar la documentación que ya cargó'], $porId[$e->Id_Proveedor]['falta_proveedor']);

        $respuesta
            ->assertJsonPath('resumen.total', 5)
            ->assertJsonPath('resumen.aprobados', 0)
            ->assertJsonPath('resumen.por_aprobar', 5)
            ->assertJsonPath('resumen.alcanzables', 2)
            ->assertJsonPath('resumen.revisiones_minimas', 5)
            ->assertJsonPath('resumen.turno', ['revision' => 2, 'compras' => 1, 'proveedor' => 2])
            ->assertJsonPath('resumen.colas.fichas', 1)
            ->assertJsonPath('resumen.colas.documentos', 4)
            ->assertJsonPath('resumen.colas.documentos_sin_registrar', 1)
            ->assertJsonPath('resumen.colas.productos', 2)
            ->assertJsonPath('resumen.colas.productos_compras', 1);
    }

    public function test_lo_que_el_panorama_promete_se_cumple_al_aprobar(): void
    {
        // El panorama dice "le falta 1 documento". Si se aprueba ese
        // documento y el proveedor NO queda aprobado, la pantalla miente.
        $proveedor = $this->proveedorListoParaRevisar();
        $this->fichaAprobada($proveedor);
        $this->producto($proveedor, estado: 'Aprobado');
        $documento = $this->documento($proveedor);
        // El resto de sus obligatorios, ya aprobados: registró su
        // documentación, así que los tiene todos (28-dic-2026).
        $this->cargarObligatoriosAprobados($proveedor);

        $this->getJson('/api/centro-aprobacion/panorama', $this->como($this->calidad))
            ->assertOk()
            ->assertJsonPath('proveedores.0.id_proveedor', $proveedor->Id_Proveedor)
            ->assertJsonPath('proveedores.0.revisiones_para_aprobar', 1);

        $this->postJson(
            '/api/centro-aprobacion/documentos/aprobar',
            ['ids' => [$documento->Id_Documento_Proveedor]],
            $this->como($this->calidad)
        )
            ->assertOk()
            ->assertJsonPath('aprobados', 1)
            ->assertJsonPath('proveedores_aprobados.0.id_proveedor', $proveedor->Id_Proveedor);

        $this->assertSame(EstadoProveedor::APROBADO, (int) $proveedor->fresh()->Id_Estado_Proveedor);
        Notification::assertSentOnDemand(ProveedorAprobadoNotification::class);

        // Ya aprobado, sale de la lista de pendientes y suma en el resumen.
        $this->getJson('/api/centro-aprobacion/panorama', $this->como($this->calidad))
            ->assertOk()
            ->assertJsonPath('resumen.aprobados', 1)
            ->assertJsonPath('resumen.por_aprobar', 0)
            ->assertJsonCount(0, 'proveedores')
            // Y pasa al filtro "Aprobados" (28-dic-2026).
            ->assertJsonCount(1, 'proveedores_ya_aprobados')
            ->assertJsonPath('proveedores_ya_aprobados.0.id_proveedor', $proveedor->Id_Proveedor);
    }

    public function test_el_proveedor_de_solo_servicios_no_necesita_producto(): void
    {
        $proveedor = $this->proveedorListoParaRevisar();
        $this->fichaAprobada($proveedor);
        $this->documento($proveedor);

        $idClase = \App\Modules\Proveedores\Models\ClaseProveedor::where('Nombre_Clase', 'Servicio')->value('Id_Clase_Proveedor');
        $proveedor->clases()->attach($idClase, ['Activo' => 1]);

        $this->getJson('/api/centro-aprobacion/panorama', $this->como($this->calidad))
            ->assertOk()
            ->assertJsonPath('proveedores.0.pasos.productos', 'no_requiere')
            ->assertJsonPath('proveedores.0.turno', 'revision')
            ->assertJsonPath('proveedores.0.revisiones_para_aprobar', 1);
    }

    // ------------------------------------------------------------------
    // Colas
    // ------------------------------------------------------------------

    public function test_la_cola_de_documentos_va_del_mas_antiguo_al_mas_nuevo(): void
    {
        $proveedor = $this->proveedorListoParaRevisar(['Fecha_Registro_Documentacion' => now()->subDays(40)]);

        $nuevo = $this->documento($proveedor, 'RUC', cargado: now()->subDays(2));
        $viejo = $this->documento($proveedor, 'IESS', cargado: now()->subDays(20));
        // Cargado antes de registrar: espera desde que registró (40 días).
        $anterior = $this->documento($proveedor, 'CGARANTIA', cargado: now()->subDays(60));
        // Ya calificado y el informativo: no son trabajo pendiente.
        $this->documento($proveedor, 'PBOMBEROS', ['Estado_Calificacion' => 'Aprobado']);
        $this->documento($proveedor, 'PCNINO');

        $respuesta = $this->getJson('/api/centro-aprobacion/documentos', $this->como($this->calidad))->assertOk();

        $this->assertSame(
            [$anterior->Id_Documento_Proveedor, $viejo->Id_Documento_Proveedor, $nuevo->Id_Documento_Proveedor],
            collect($respuesta->json('documentos'))->pluck('id_documento_proveedor')->all()
        );
        $this->assertSame([40, 20, 2], collect($respuesta->json('documentos'))->pluck('dias_espera')->all());
    }

    public function test_los_documentos_de_quien_no_registro_su_documentacion_no_entran_salvo_que_se_pidan(): void
    {
        $registrado = $this->proveedorListoParaRevisar();
        $sinRegistrar = $this->proveedor(['Porcentaje_Completado_Ficha' => 100]);

        $uno = $this->documento($registrado);
        $otro = $this->documento($sinRegistrar);

        $this->getJson('/api/centro-aprobacion/documentos', $this->como($this->calidad))
            ->assertOk()
            ->assertJsonCount(1, 'documentos')
            ->assertJsonPath('documentos.0.id_documento_proveedor', $uno->Id_Documento_Proveedor);

        $todos = $this->getJson('/api/centro-aprobacion/documentos?incluir_sin_registrar=1', $this->como($this->calidad))->assertOk();

        $this->assertEqualsCanonicalizing(
            [$uno->Id_Documento_Proveedor, $otro->Id_Documento_Proveedor],
            collect($todos->json('documentos'))->pluck('id_documento_proveedor')->all()
        );
    }

    public function test_la_cola_avisa_antes_lo_que_impediria_aprobar(): void
    {
        $proveedor = $this->proveedorListoParaRevisar();

        $sinFecha = $this->documento($proveedor, 'LUAE');
        $vencido = $this->documento($proveedor, 'ARCSA', ['Fecha_Caducidad' => now()->subDay()->toDateString()]);
        $vigente = $this->documento($proveedor, 'CC', ['Fecha_Caducidad' => now()->addYear()->toDateString()]);

        $porId = collect(
            $this->getJson('/api/centro-aprobacion/documentos', $this->como($this->calidad))->assertOk()->json('documentos')
        )->keyBy('id_documento_proveedor');

        $this->assertSame('falta_fecha', $porId[$sinFecha->Id_Documento_Proveedor]['bloqueo']);
        $this->assertSame('vencido', $porId[$vencido->Id_Documento_Proveedor]['bloqueo']);
        $this->assertNull($porId[$vigente->Id_Documento_Proveedor]['bloqueo']);
    }

    public function test_la_cola_de_productos_solo_trae_los_que_esperan_la_segunda_revision(): void
    {
        $proveedor = $this->proveedorListoParaRevisar();

        $enCalidad = $this->producto($proveedor);
        $this->producto($proveedor, Producto::ETAPA_COMPRAS);
        $this->producto($proveedor, estado: 'Aprobado');

        $this->getJson('/api/centro-aprobacion/productos', $this->como($this->calidad))
            ->assertOk()
            ->assertJsonCount(1, 'productos')
            ->assertJsonPath('productos.0.id_producto', $enCalidad->Id_Producto)
            ->assertJsonPath('productos.0.bloqueo', null);
    }

    public function test_la_cola_de_fichas_solo_trae_las_completas_sin_calificar(): void
    {
        $porCalificar = $this->proveedor(['Porcentaje_Completado_Ficha' => 100]);
        $yaAprobada = $this->proveedor(['Porcentaje_Completado_Ficha' => 100]);
        $this->fichaAprobada($yaAprobada);
        $this->proveedor(['Porcentaje_Completado_Ficha' => 80]);

        $this->getJson('/api/centro-aprobacion/fichas', $this->como($this->calidad))
            ->assertOk()
            ->assertJsonCount(1, 'fichas')
            ->assertJsonPath('fichas.0.id_proveedor', $porCalificar->Id_Proveedor);
    }

    public function test_no_se_ve_nada_de_otra_empresa(): void
    {
        $otraEmpresa = $this->crearEmpresa();
        [, $ajeno] = $this->crearProveedorConUsuario($otraEmpresa, [
            'Porcentaje_Completado_Ficha' => 100,
            'Fecha_Registro_Documentacion' => now(),
        ]);
        $documentoAjeno = $this->documento($ajeno);
        $productoAjeno = $this->producto($ajeno);

        $this->getJson('/api/centro-aprobacion/panorama', $this->como($this->calidad))->assertOk()->assertJsonPath('resumen.total', 0);
        $this->getJson('/api/centro-aprobacion/documentos?incluir_sin_registrar=1', $this->como($this->calidad))->assertOk()->assertJsonCount(0, 'documentos');
        $this->getJson('/api/centro-aprobacion/productos', $this->como($this->calidad))->assertOk()->assertJsonCount(0, 'productos');
        $this->getJson('/api/centro-aprobacion/fichas', $this->como($this->calidad))->assertOk()->assertJsonCount(0, 'fichas');

        // Y tampoco se puede aprobar lo ajeno adivinando el número.
        $this->postJson('/api/centro-aprobacion/documentos/aprobar', ['ids' => [$documentoAjeno->Id_Documento_Proveedor]], $this->como($this->calidad))
            ->assertOk()
            ->assertJsonPath('aprobados', 0)
            ->assertJsonPath('resultados.0.motivo', 'Ya no está disponible.');
        $this->postJson('/api/centro-aprobacion/productos/aprobar', ['ids' => [$productoAjeno->Id_Producto]], $this->como($this->calidad))
            ->assertOk()
            ->assertJsonPath('aprobados', 0);

        $this->assertNull($documentoAjeno->fresh()->Estado_Calificacion);
        $this->assertSame('Pendiente', $productoAjeno->fresh()->Estado_Calificacion);
    }

    // ------------------------------------------------------------------
    // Aprobar varios
    // ------------------------------------------------------------------

    public function test_aprobar_varios_documentos_aprueba_los_que_puede_y_explica_los_que_no(): void
    {
        $proveedor = $this->proveedorListoParaRevisar();

        $bueno = $this->documento($proveedor, 'RUC');
        $otroBueno = $this->documento($proveedor, 'IESS');
        $sinFecha = $this->documento($proveedor, 'LUAE');
        $yaCalificado = $this->documento($proveedor, 'CGARANTIA', [
            'Estado_Calificacion' => 'Rechazado',
            'Comentario_Calificacion' => 'Falta la firma.',
        ]);

        $respuesta = $this->postJson('/api/centro-aprobacion/documentos/aprobar', [
            'ids' => [
                $bueno->Id_Documento_Proveedor,
                $sinFecha->Id_Documento_Proveedor,
                $yaCalificado->Id_Documento_Proveedor,
                $otroBueno->Id_Documento_Proveedor,
            ],
        ], $this->como($this->calidad))
            ->assertOk()
            ->assertJsonPath('aprobados', 2)
            ->assertJsonPath('no_aprobados', 2);

        $porId = collect($respuesta->json('resultados'))->keyBy('id');

        $this->assertTrue($porId[$bueno->Id_Documento_Proveedor]['aprobado']);
        $this->assertTrue($porId[$otroBueno->Id_Documento_Proveedor]['aprobado']);
        $this->assertFalse($porId[$sinFecha->Id_Documento_Proveedor]['aprobado']);
        $this->assertStringContainsStringIgnoringCase('caducidad', $porId[$sinFecha->Id_Documento_Proveedor]['motivo']);
        $this->assertSame('Otra persona ya lo calificó.', $porId[$yaCalificado->Id_Documento_Proveedor]['motivo']);

        $this->assertSame('Aprobado', $bueno->fresh()->Estado_Calificacion);
        $this->assertSame('Aprobado', $otroBueno->fresh()->Estado_Calificacion);
        $this->assertNull($sinFecha->fresh()->Estado_Calificacion);
        // El rechazo de otra persona no se pisa.
        $this->assertSame('Rechazado', $yaCalificado->fresh()->Estado_Calificacion);
        $this->assertSame('Falta la firma.', $yaCalificado->fresh()->Comentario_Calificacion);
    }

    public function test_aprobar_varios_productos_no_toca_los_que_esperan_la_primera_revision(): void
    {
        $proveedor = $this->proveedorListoParaRevisar();

        $uno = $this->producto($proveedor);
        $dos = $this->producto($proveedor);
        $enCompras = $this->producto($proveedor, Producto::ETAPA_COMPRAS);

        $this->postJson('/api/centro-aprobacion/productos/aprobar', [
            'ids' => [$uno->Id_Producto, $dos->Id_Producto, $enCompras->Id_Producto],
        ], $this->como($this->calidad))
            ->assertOk()
            ->assertJsonPath('aprobados', 2)
            ->assertJsonPath('no_aprobados', 1);

        $this->assertSame('Aprobado', $uno->fresh()->Estado_Calificacion);
        $this->assertSame('Aprobado', $dos->fresh()->Estado_Calificacion);
        $this->assertSame('Pendiente', $enCompras->fresh()->Estado_Calificacion);
        $this->assertSame(Producto::ETAPA_COMPRAS, $enCompras->fresh()->Etapa_Aprobacion);
    }

    public function test_el_lote_tiene_tope_y_exige_al_menos_uno(): void
    {
        config(['portal.centro_aprobacion.max_por_lote' => 2]);

        $this->postJson('/api/centro-aprobacion/documentos/aprobar', ['ids' => [1, 2, 3]], $this->como($this->calidad))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids');

        $this->postJson('/api/centro-aprobacion/documentos/aprobar', ['ids' => []], $this->como($this->calidad))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids');

        $this->postJson('/api/centro-aprobacion/productos/aprobar', ['ids' => ['abc']], $this->como($this->calidad))
            ->assertUnprocessable();
    }

    // ------------------------------------------------------------------
    // El documento que llegó después de registrar la calificación
    // ------------------------------------------------------------------

    public function test_un_documento_nuevo_se_puede_calificar_aunque_la_calificacion_ya_este_registrada(): void
    {
        // Caso real del 15-dic: 9 documentos subidos DESPUÉS de que se
        // registró la calificación quedaron sin que nadie pudiera revisarlos.
        $proveedor = $this->proveedorListoParaRevisar(['Fecha_Registro_Calificacion_Documentos' => now()->subDays(10)]);

        $yaDecidido = $this->documento($proveedor, 'RUC', ['Estado_Calificacion' => 'Aprobado']);
        $nuevo = $this->documento($proveedor, 'IESS');

        $servicio = app(CalificacionProveedorService::class);

        $servicio->calificarDocumento($this->calidad, $this->empresa->Id_Empresa, $nuevo->Id_Documento_Proveedor, true, null);
        $this->assertSame('Aprobado', $nuevo->fresh()->Estado_Calificacion);

        // Lo ya decidido sigue cerrado: eso es lo que protege el registro.
        try {
            $servicio->calificarDocumento($this->calidad, $this->empresa->Id_Empresa, $yaDecidido->Id_Documento_Proveedor, false, 'Cambio de opinión.');
            $this->fail('No debería dejar recalificar un documento ya decidido con la calificación registrada.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('documento', $e->errors());
        }

        $this->assertSame('Aprobado', $yaDecidido->fresh()->Estado_Calificacion);
    }
}
