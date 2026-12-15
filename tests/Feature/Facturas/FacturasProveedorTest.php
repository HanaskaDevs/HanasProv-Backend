<?php

namespace Tests\Feature\Facturas;

use App\Models\Empresa;
use App\Modules\Auth\Models\Usuario;
use App\Modules\Proveedores\Models\Proveedor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Facturas del proveedor (15-dic-2026): se leen en vivo de Business Central
 * y cada proveedor ve SOLO las suyas. BC se simula con Http::fake: ninguna
 * de estas pruebas sale a la red.
 */
class FacturasProveedorTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bc.tenant_id' => 'tenant-de-prueba',
            'bc.client_id' => 'cliente-de-prueba',
            'bc.client_secret' => 'secreto-de-prueba',
            'bc.entorno_lectura' => 'Production',
            'portal.facturas.habilitado' => true,
            'portal.facturas.exigir_verificacion' => true,
        ]);

        Cache::flush();
        $this->travelTo('2026-12-15 10:00:00');

        // Codigo_Company_BC no está en $fillable de Empresa: con create()
        // se descartaba en silencio y la empresa quedaba sin compañía de BC.
        $this->empresa = $this->crearEmpresa();
        $this->empresa->forceFill(['Codigo_Company_BC' => 'CF'])->save();
    }

    /** @return array{0: Usuario, 1: Proveedor} */
    private function proveedorEnBc(string $codigo = 'PROV-T00001', ?string $correoBc = null): array
    {
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($this->empresa);

        DB::table('BC_Ficha_Proveedor')->insert([
            'Empresa' => $this->empresa->Empresa_BC,
            'Nro_Proveedor' => $codigo,
            'Nombre' => 'PRUEBA',
            'Nro_Identificacion' => $proveedor->Ruc,
            // Por defecto, la ficha de BC tiene el correo de la cuenta: es
            // el proveedor verificado.
            'Email' => $correoBc ?? $usuario->Email,
            'Fecha_Registro' => now(),
        ]);

        return [$usuario, $proveedor];
    }

    /** @param  array<int, array<string, mixed>>  $filas */
    private function bcResponde(array $filas): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'token-de-prueba']),
            'api.businesscentral.dynamics.com/*' => Http::response(['value' => $filas]),
        ]);
    }

    /** @return array<string, mixed> */
    private function movimiento(array $extra = []): array
    {
        return [
            'Entry_No' => 1001,
            'Vendor_No' => 'PROV-T00001',
            'Posting_Date' => '2026-12-01',
            'Document_Date' => '2026-11-30',
            'Document_Type' => 'Invoice',
            'Document_No' => 'CP-FCR-00000001',
            'External_Document_No' => '001004000001570',
            'Description' => 'Pedido CP-PD-0000039519',
            'Currency_Code' => '',
            'Original_Amount' => -382.06,
            'Remaining_Amount' => -360.47,
            'Due_Date' => '2026-12-29',
            'Open' => true,
            'Closed_at_Date' => '0001-01-01',
            ...$extra,
        ];
    }

    private function filtroEnviado(): string
    {
        $filtro = '';

        Http::assertSent(function (PeticionHttp $peticion) use (&$filtro) {
            if (str_contains($peticion->url(), 'api.businesscentral.dynamics.com')) {
                $filtro = (string) ($peticion->data()['$filter'] ?? '');

                return true;
            }

            return false;
        });

        return $filtro;
    }

    public function test_el_proveedor_ve_su_factura_pendiente_con_signos_y_numero_legibles(): void
    {
        [$usuario] = $this->proveedorEnBc();
        $this->bcResponde([$this->movimiento()]);

        $respuesta = $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($usuario, $this->empresa))->assertOk();

        $respuesta->assertJsonPath('estado', 'ok')
            ->assertJsonPath('desactualizado', false)
            ->assertJsonPath('documentos.0.tipo', 'factura')
            ->assertJsonPath('documentos.0.numero', '001-004-000001570')
            ->assertJsonPath('documentos.0.pedido', 'CP-PD-0000039519')
            ->assertJsonPath('documentos.0.estado', 'pendiente')
            ->assertJsonPath('documentos.0.fecha_vencimiento', '2026-12-29')
            ->assertJsonPath('documentos.0.fecha_pago', null)
            ->assertJsonPath('documentos.0.dias_para_vencer', 14)
            ->assertJsonPath('documentos.0.moneda', 'USD');

        // En BC la factura es negativa; al proveedor se le muestra en positivo.
        $this->assertEqualsWithDelta(382.06, $respuesta->json('documentos.0.valor'), 0.001);
        $this->assertEqualsWithDelta(360.47, $respuesta->json('documentos.0.pendiente'), 0.001);
        $this->assertEqualsWithDelta(21.59, $respuesta->json('documentos.0.descontado'), 0.001);
        $this->assertEqualsWithDelta(360.47, $respuesta->json('resumen.total_pendiente'), 0.001);

        // Lo que se le pidió a BC: su código, solo facturas y notas de
        // crédito abiertas, en Production y en la compañía de la empresa.
        $filtro = $this->filtroEnviado();
        $this->assertStringContainsString("Vendor_No eq 'PROV-T00001'", $filtro);
        $this->assertStringContainsString("Document_Type eq 'Invoice' or Document_Type eq 'Credit Memo'", $filtro);
        $this->assertStringContainsString('Open eq true', $filtro);
        $this->assertStringContainsString('Reversed eq false', $filtro);
        Http::assertSent(fn (PeticionHttp $p) => str_contains($p->url(), "/Production/ODataV4/Company('CF')/Movs_proveedores_Excel"));
    }

    public function test_cada_proveedor_consulta_solo_su_codigo(): void
    {
        [$uno] = $this->proveedorEnBc('PROV-T00001');
        [$otro] = $this->proveedorEnBc('PROV-T00002');
        $this->bcResponde([]);

        $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($otro, $this->empresa))->assertOk();

        $filtro = $this->filtroEnviado();
        $this->assertStringContainsString("Vendor_No eq 'PROV-T00002'", $filtro);
        $this->assertStringNotContainsString('PROV-T00001', $filtro);

        // Y no hay forma de pedir el de otro por parámetro: se ignora.
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'token-de-prueba']),
            'api.businesscentral.dynamics.com/*' => Http::response(['value' => []]),
        ]);
        $this->getJson('/api/facturas/pendientes?proveedor=PROV-T00002&Vendor_No=PROV-T00002&actualizar=1', $this->cabecerasComo($uno, $this->empresa))->assertOk();
        Http::assertSent(fn (PeticionHttp $p) => str_contains($p->url(), 'businesscentral')
            && str_contains((string) ($p->data()['$filter'] ?? ''), "Vendor_No eq 'PROV-T00001'")
            && ! str_contains((string) ($p->data()['$filter'] ?? ''), 'PROV-T00002'));
    }

    public function test_un_ruc_con_varias_fichas_en_bc_junta_sus_codigos(): void
    {
        [$usuario, $proveedor] = $this->proveedorEnBc('PROV-T00001');
        DB::table('BC_Ficha_Proveedor')->insert([
            'Empresa' => $this->empresa->Empresa_BC,
            'Nro_Proveedor' => 'PROV-T00009',
            'Nombre' => 'INACTIVO PRUEBA',
            'Nro_Identificacion' => $proveedor->Ruc,
            'Fecha_Registro' => now(),
        ]);
        $this->bcResponde([]);

        $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($usuario, $this->empresa))->assertOk();

        $this->assertStringContainsString("(Vendor_No eq 'PROV-T00001' or Vendor_No eq 'PROV-T00009')", $this->filtroEnviado());
    }

    public function test_un_usuario_interno_no_consulta_facturas(): void
    {
        $this->bcResponde([]);

        foreach (['Sistemas', 'Admin', 'Compras', 'Calidad', 'Guardia', 'Bodega'] as $rol) {
            $interno = $this->crearUsuarioInterno($this->empresa, $rol);

            $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($interno, $this->empresa))->assertForbidden();
            $this->getJson('/api/facturas/pagadas', $this->cabecerasComo($interno, $this->empresa))->assertForbidden();
        }

        Http::assertNothingSent();
    }

    public function test_sin_sesion_responde_401(): void
    {
        $this->getJson('/api/facturas/pendientes')->assertUnauthorized();
        $this->getJson('/api/facturas/pagadas')->assertUnauthorized();
    }

    public function test_si_el_correo_de_la_cuenta_no_esta_en_la_ficha_de_bc_no_se_muestran_facturas(): void
    {
        // El RUC lo escribe el proveedor: si su correo no figura en la ficha
        // de BC de ese RUC, no se consulta nada.
        [$usuario] = $this->proveedorEnBc('PROV-T00001', 'cobranzas@otraempresa.com.ec');
        $this->bcResponde([$this->movimiento()]);

        $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($usuario, $this->empresa))
            ->assertOk()
            ->assertJsonPath('estado', 'sin_verificar')
            ->assertJsonCount(0, 'documentos');

        Http::assertNothingSent();
    }

    public function test_cambiar_el_ruc_al_de_otro_proveedor_no_abre_sus_facturas(): void
    {
        // La ficha de BC de la víctima tiene SU correo, de otro dominio que
        // el del curioso (los usuarios de prueba comparten @test.local, y un
        // dominio propio compartido sí verifica).
        [, $proveedorVictima] = $this->proveedorEnBc('PROV-T00001', 'pagos@victima-prueba.com.ec');
        [$curioso, $proveedorCurioso] = $this->proveedorEnBc('PROV-T00002');
        $this->bcResponde([$this->movimiento()]);

        // El curioso deja de existir como dueño de ese RUC y se pone el de
        // la víctima (lo que permitiría la ficha si la víctima no estuviera
        // registrada en el portal).
        $rucVictima = $proveedorVictima->Ruc;
        $proveedorVictima->forceFill(['Ruc' => $this->rucFalso()])->save();
        $proveedorCurioso->forceFill(['Ruc' => $rucVictima])->save();

        $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($curioso, $this->empresa))
            ->assertOk()
            ->assertJsonPath('estado', 'sin_verificar');

        Http::assertNothingSent();
    }

    public function test_el_dominio_propio_verifica_pero_un_dominio_generico_no(): void
    {
        [$usuario] = $this->proveedorEnBc('PROV-T00001', 'gerencia@empresa-prueba.com.ec; pagos@empresa-prueba.com.ec');
        $this->bcResponde([]);

        // Otro correo de la misma empresa: pasa.
        $usuario->forceFill(['Email' => 'ventas@empresa-prueba.com.ec'])->save();
        $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($usuario->fresh(), $this->empresa))
            ->assertOk()->assertJsonPath('estado', 'ok');

        // Dos @gmail.com distintos no prueban que sean la misma empresa.
        [$otro] = $this->proveedorEnBc('PROV-T00002', 'alguien@gmail.com');
        $otro->forceFill(['Email' => 'otrapersona@gmail.com'])->save();
        $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($otro->fresh(), $this->empresa))
            ->assertOk()->assertJsonPath('estado', 'sin_verificar');
    }

    public function test_proveedor_que_no_existe_en_bc_recibe_lista_vacia_sin_consultar(): void
    {
        [$usuario] = $this->crearProveedorConUsuario($this->empresa);
        $this->bcResponde([$this->movimiento()]);

        $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($usuario, $this->empresa))
            ->assertOk()
            ->assertJsonPath('estado', 'sin_registros')
            ->assertJsonCount(0, 'documentos');

        Http::assertNothingSent();
    }

    public function test_estados_vencida_nota_de_credito_y_resumen(): void
    {
        [$usuario] = $this->proveedorEnBc();
        $this->bcResponde([
            $this->movimiento(['Entry_No' => 1, 'Due_Date' => '2026-12-29', 'Original_Amount' => -100, 'Remaining_Amount' => -100]),
            $this->movimiento(['Entry_No' => 2, 'Due_Date' => '2026-12-10', 'Original_Amount' => -200, 'Remaining_Amount' => -150, 'External_Document_No' => '001001000000002']),
            // Vence hoy: todavía no está vencida.
            $this->movimiento(['Entry_No' => 3, 'Due_Date' => '2026-12-15', 'Original_Amount' => -50, 'Remaining_Amount' => -50]),
            $this->movimiento(['Entry_No' => 4, 'Document_Type' => 'Credit Memo', 'Due_Date' => '2026-12-01', 'Original_Amount' => 30, 'Remaining_Amount' => 30, 'Description' => 'Devolución CP-DV-1']),
        ]);

        $r = $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($usuario, $this->empresa))->assertOk();

        // Orden: por vencimiento, lo más urgente arriba.
        $this->assertSame([4, 2, 3, 1], array_column($r->json('documentos'), 'id'));

        $porId = collect($r->json('documentos'))->keyBy('id');
        $this->assertSame('vencida', $porId[2]['estado']);
        $this->assertSame(-5, $porId[2]['dias_para_vencer']);
        $this->assertSame('pendiente', $porId[3]['estado']);
        $this->assertSame(0, $porId[3]['dias_para_vencer']);
        $this->assertSame('nota_credito', $porId[4]['tipo']);
        $this->assertSame('por_aplicar', $porId[4]['estado']);
        $this->assertNull($porId[4]['pedido']);
        // La nota de crédito resta.
        $this->assertEqualsWithDelta(-30, $porId[4]['pendiente'], 0.001);

        $this->assertEqualsWithDelta(270, $r->json('resumen.total_pendiente'), 0.001);
        $this->assertEqualsWithDelta(150, $r->json('resumen.total_vencido'), 0.001);
        $this->assertEqualsWithDelta(150, $r->json('resumen.total_por_vencer'), 0.001);
        $this->assertEqualsWithDelta(30, $r->json('resumen.total_notas_credito'), 0.001);
        $this->assertSame(3, $r->json('resumen.cantidad_facturas'));
        $this->assertSame(1, $r->json('resumen.cantidad_vencidas'));
        $this->assertSame('2026-12-15', $r->json('resumen.proximo_vencimiento'));
    }

    public function test_pagadas_filtra_por_fecha_de_pago_y_ordena_de_la_mas_reciente(): void
    {
        [$usuario] = $this->proveedorEnBc();
        $this->bcResponde([
            $this->movimiento(['Entry_No' => 1, 'Open' => false, 'Remaining_Amount' => 0, 'Closed_at_Date' => '2026-11-20']),
            $this->movimiento(['Entry_No' => 2, 'Open' => false, 'Remaining_Amount' => 0, 'Closed_at_Date' => '2026-12-10', 'Original_Amount' => -1000]),
            $this->movimiento(['Entry_No' => 3, 'Open' => false, 'Remaining_Amount' => 0, 'Closed_at_Date' => '2026-12-10', 'Document_Type' => 'Credit Memo', 'Original_Amount' => 40]),
        ]);

        $r = $this->getJson('/api/facturas/pagadas?desde=2026-11-01&hasta=2026-12-15', $this->cabecerasComo($usuario, $this->empresa))->assertOk();

        $r->assertJsonPath('desde', '2026-11-01')->assertJsonPath('hasta', '2026-12-15');
        $this->assertSame([3, 2, 1], array_column($r->json('documentos'), 'id'));
        $this->assertSame(['aplicada', 'pagada', 'pagada'], array_column($r->json('documentos'), 'estado'));
        $this->assertSame('2026-12-10', $r->json('documentos.1.fecha_pago'));
        $this->assertEqualsWithDelta(1382.06, $r->json('resumen.total_pagado'), 0.001);
        $this->assertSame(2, $r->json('resumen.cantidad_pagadas'));
        $this->assertEqualsWithDelta(0, $r->json('resumen.total_pendiente'), 0.001);

        $filtro = $this->filtroEnviado();
        $this->assertStringContainsString('Open eq false', $filtro);
        $this->assertStringContainsString('Closed_at_Date ge 2026-11-01', $filtro);
        $this->assertStringContainsString('Closed_at_Date le 2026-12-15', $filtro);
    }

    public function test_pagadas_sin_fechas_usa_el_rango_por_defecto_y_valida_el_tope(): void
    {
        config(['portal.facturas.dias_pagadas' => 90, 'portal.facturas.max_dias_rango' => 366]);
        [$usuario] = $this->proveedorEnBc();
        $this->bcResponde([]);
        $cabeceras = $this->cabecerasComo($usuario, $this->empresa);

        $this->getJson('/api/facturas/pagadas', $cabeceras)
            ->assertOk()
            ->assertJsonPath('desde', '2026-09-16')
            ->assertJsonPath('hasta', '2026-12-15');

        $this->getJson('/api/facturas/pagadas?desde=2025-01-01&hasta=2026-12-15', $cabeceras)->assertUnprocessable();
        $this->getJson('/api/facturas/pagadas?desde=2026-12-10&hasta=2026-12-01', $cabeceras)->assertUnprocessable();
        $this->getJson('/api/facturas/pagadas?desde=15/12/2026', $cabeceras)->assertUnprocessable();
        $this->getJson("/api/facturas/pagadas?desde=2026-12-01' or 1 eq 1", $cabeceras)->assertUnprocessable();
    }

    public function test_la_respuesta_se_guarda_y_actualizar_vuelve_a_consultar(): void
    {
        [$usuario] = $this->proveedorEnBc();
        $this->bcResponde([$this->movimiento()]);
        $cabeceras = $this->cabecerasComo($usuario, $this->empresa);
        $aBc = fn () => Http::recorded(fn (PeticionHttp $p) => str_contains($p->url(), 'businesscentral'))->count();

        $this->getJson('/api/facturas/pendientes', $cabeceras)->assertOk();
        $this->getJson('/api/facturas/pendientes', $cabeceras)->assertOk();
        $this->assertSame(1, $aBc(), 'La segunda consulta debe salir de la caché.');

        // "Actualizar" recién hecho: no se vuelve a pedir (una vez por minuto).
        $this->getJson('/api/facturas/pendientes?actualizar=1', $cabeceras)->assertOk();
        $this->assertSame(1, $aBc());

        $this->travel(2)->minutes();
        $this->getJson('/api/facturas/pendientes?actualizar=1', $cabeceras)->assertOk();
        $this->assertSame(2, $aBc());

        // Pasado el tiempo de la caché, se consulta sola.
        $this->travel(11)->minutes();
        $this->getJson('/api/facturas/pendientes', $cabeceras)->assertOk();
        $this->assertSame(3, $aBc());
    }

    public function test_si_bc_falla_se_muestra_la_ultima_respuesta_buena_avisando(): void
    {
        [$usuario] = $this->proveedorEnBc();
        // Un solo fake con interruptor: un segundo Http::fake no reemplaza
        // al primero (gana el que se registró antes).
        $bcCaido = false;
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'token-de-prueba']),
            'api.businesscentral.dynamics.com/*' => function () use (&$bcCaido) {
                return $bcCaido
                    ? Http::response(['error' => ['message' => 'Too many error requests']], 429)
                    : Http::response(['value' => [$this->movimiento()]]);
            },
        ]);
        $cabeceras = $this->cabecerasComo($usuario, $this->empresa);

        $this->getJson('/api/facturas/pendientes', $cabeceras)->assertOk()->assertJsonPath('desactualizado', false);

        $this->travel(30)->minutes();
        $bcCaido = true;

        $this->getJson('/api/facturas/pendientes', $cabeceras)
            ->assertOk()
            ->assertJsonPath('desactualizado', true)
            ->assertJsonCount(1, 'documentos');
    }

    public function test_si_bc_falla_y_no_hay_respuesta_guardada_responde_503_sin_detalles(): void
    {
        [$usuario] = $this->proveedorEnBc();
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'token-de-prueba']),
            'api.businesscentral.dynamics.com/*' => Http::response(['error' => ['message' => 'detalle interno de BC']], 500),
        ]);

        $respuesta = $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($usuario, $this->empresa))
            ->assertStatus(503);

        // Nada del error de BC (URLs, nombres de servicio) llega al proveedor.
        $this->assertStringNotContainsString('BC', $respuesta->getContent());
        $this->assertStringNotContainsString('detalle interno', $respuesta->getContent());
    }

    public function test_apagado_por_configuracion_responde_503(): void
    {
        config(['portal.facturas.habilitado' => false]);
        [$usuario] = $this->proveedorEnBc();
        $this->bcResponde([$this->movimiento()]);

        $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($usuario, $this->empresa))->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_bc_paginado_trae_todas_las_paginas(): void
    {
        [$usuario] = $this->proveedorEnBc();
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'token-de-prueba']),
            'api.businesscentral.dynamics.com/*' => Http::sequence()
                ->push(['value' => [$this->movimiento(['Entry_No' => 1])], '@odata.nextLink' => 'https://api.businesscentral.dynamics.com/v2.0/siguiente?$skiptoken=1'])
                ->push(['value' => [$this->movimiento(['Entry_No' => 2])]]),
        ]);

        $this->getJson('/api/facturas/pendientes', $this->cabecerasComo($usuario, $this->empresa))
            ->assertOk()
            ->assertJsonCount(2, 'documentos');
    }
}
