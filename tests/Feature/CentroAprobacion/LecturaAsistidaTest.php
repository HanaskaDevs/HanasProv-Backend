<?php

namespace Tests\Feature\CentroAprobacion;

use Anthropic\Messages\Usage;
use App\Models\Empresa;
use App\Modules\Asistente\Models\AsistenteConsumo;
use App\Modules\Asistente\Services\AsistentePresupuestoService;
use App\Modules\Auth\Models\Usuario;
use App\Modules\Centro_Aprobacion\Services\LectorDocumentosIA;
use App\Modules\Documentos_Proveedor\Models\Archivo;
use App\Modules\Documentos_Proveedor\Models\DocumentoProveedor;
use App\Modules\Documentos_Proveedor\Models\TipoDocumento;
use App\Modules\Proveedores\Models\Banco;
use App\Modules\Proveedores\Models\Proveedor;
use App\Modules\Proveedores\Models\ProveedorCuentaBancaria;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Lectura asistida: Hana lee el PDF y lo contrasta con la ficha.
 *
 * NINGUNA de estas pruebas sale a internet ni manda un documento a ningún
 * lado: el lector se reemplaza por uno de mentira, y la única prueba que usa
 * el lector real le da una conexión simulada.
 *
 * Lo que importa probar: que está apagada salvo que alguien la encienda, que
 * cada documento se paga una sola vez, que tiene su propio tope de gasto, que
 * lo exacto (identificación, cuenta) se compara en el portal y no se le cree
 * al modelo, y que la lectura NUNCA califica.
 */
class LecturaAsistidaTest extends TestCase
{
    private Empresa $empresa;

    private Usuario $calidad;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('repositorio_proveedores');

        $this->empresa = $this->crearEmpresa();
        $this->calidad = $this->crearUsuarioInterno($this->empresa, 'Calidad');
    }

    private function encender(): void
    {
        config([
            'portal.centro_aprobacion.lectura.habilitada' => true,
            'portal.centro_aprobacion.lectura.limite_mensual_usd' => 1000,
            'services.anthropic.api_key' => 'clave-de-prueba',
        ]);
    }

    private function proveedor(array $extra = []): Proveedor
    {
        [, $proveedor] = $this->crearProveedorConUsuario($this->empresa, [
            'Porcentaje_Completado_Ficha' => 100,
            'Fecha_Registro_Documentacion' => now()->subDays(3),
            ...$extra,
        ]);

        return $proveedor;
    }

    private function documento(Proveedor $proveedor, string $codigo = 'RUC', array $extra = []): DocumentoProveedor
    {
        $ruta = "tests/{$codigo}-{$proveedor->Id_Proveedor}.pdf";
        Storage::disk('repositorio_proveedores')->put($ruta, "%PDF-1.4\n% documento de prueba, sin datos reales\n");

        $archivo = Archivo::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Nombre_Original' => "{$codigo}.pdf",
            'Ruta_Almacenamiento' => $ruta,
            'Hash_Archivo' => hash('sha256', $ruta),
            'Tipo_Mime' => 'application/pdf',
            'Tamano_Bytes' => 64,
            'Categoria_Archivo' => 'test',
            'Id_Usuario_Carga' => $this->calidad->Id_Usuario,
            'Fecha_Carga' => now(),
            'Activo' => 1,
        ]);

        return DocumentoProveedor::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Id_Tipo_Documento' => TipoDocumento::where('Codigo_Archivo', $codigo)->firstOrFail()->Id_Tipo_Documento,
            'Id_Archivo' => $archivo->Id_Archivo,
            'Estado' => 'Vigente',
            'Activo' => 1,
            'Fecha_Creacion' => now(),
            ...$extra,
        ]);
    }

    private function uso(int $entrada = 6000, int $salida = 500): Usage
    {
        return Usage::with(
            cacheCreation: null,
            cacheCreationInputTokens: 0,
            cacheReadInputTokens: 0,
            inferenceGeo: null,
            inputTokens: $entrada,
            outputTokens: $salida,
            outputTokensDetails: null,
            serverToolUse: null,
            serviceTier: null,
        );
    }

    /** Lo que devolvería el modelo para un documento en orden. */
    private function lecturaEnOrden(Proveedor $proveedor, array $cambios = []): array
    {
        return [
            'tipo_detectado' => 'Registro único de contribuyentes',
            'corresponde_al_tipo' => 'si',
            'legible' => 'si',
            'titular' => $proveedor->Razon_Social,
            'identificacion' => $proveedor->Ruc,
            'coincide_titular' => 'si',
            'fecha_emision' => '2026-11-03',
            'fecha_caducidad' => '',
            'banco' => '',
            'numero_cuenta' => '',
            'observaciones' => [],
            'sugerencia' => 'aprobar',
            'motivo_sugerido' => '',
            ...$cambios,
        ];
    }

    /**
     * Reemplaza el lector por uno que responde lo que se le diga y cuenta
     * cuántas veces lo llamaron.
     *
     * @param  array<string, mixed>|null|\Throwable  $respuesta
     */
    private function lectorFalso(array|\Throwable|null $respuesta, bool $rechazo = false): object
    {
        $uso = $this->uso();

        $falso = new class($respuesta, $uso, $rechazo) extends LectorDocumentosIA
        {
            public int $llamadas = 0;

            public ?string $ultimoPedido = null;

            public function __construct(public array|\Throwable|null $respuesta, private Usage $uso, private bool $rechazo)
            {
            }

            public function leer(string $pdfBase64, string $titulo, string $instrucciones, string $pedido, array $esquema): array
            {
                $this->llamadas++;
                $this->ultimoPedido = $pedido;

                if ($this->respuesta instanceof \Throwable) {
                    throw $this->respuesta;
                }

                return ['datos' => $this->respuesta, 'uso' => $this->uso, 'rechazo' => $this->rechazo];
            }
        };

        $this->app->instance(LectorDocumentosIA::class, $falso);

        return $falso;
    }

    private function leer(DocumentoProveedor $documento, ?Usuario $usuario = null)
    {
        return $this->postJson(
            "/api/centro-aprobacion/documentos/{$documento->Id_Documento_Proveedor}/lectura",
            [],
            $this->cabecerasComo($usuario ?? $this->calidad, $this->empresa)
        );
    }

    private function consumoDeLecturas(): int
    {
        return AsistenteConsumo::where('Id_Empresa', $this->empresa->Id_Empresa)
            ->where('Origen', AsistentePresupuestoService::ORIGEN_LECTURA)
            ->count();
    }

    // ------------------------------------------------------------------

    public function test_esta_apagada_mientras_nadie_la_encienda(): void
    {
        $documento = $this->documento($this->proveedor());
        $lector = $this->lectorFalso($this->lecturaEnOrden($documento->proveedor));

        $this->getJson('/api/centro-aprobacion/panorama', $this->cabecerasComo($this->calidad, $this->empresa))
            ->assertOk()
            ->assertJsonPath('lectura_asistida', ['habilitada' => false, 'disponible' => false, 'aviso' => null]);

        $this->leer($documento)->assertUnprocessable()->assertJsonValidationErrors('lectura');

        $this->assertSame(0, $lector->llamadas, 'Apagada, ningún documento puede salir del portal.');
        $this->assertSame(0, $this->consumoDeLecturas());
    }

    public function test_encendida_pero_sin_clave_del_servicio_sigue_apagada(): void
    {
        config(['portal.centro_aprobacion.lectura.habilitada' => true, 'services.anthropic.api_key' => null]);

        $documento = $this->documento($this->proveedor());
        $lector = $this->lectorFalso($this->lecturaEnOrden($documento->proveedor));

        $this->leer($documento)->assertUnprocessable();
        $this->assertSame(0, $lector->llamadas);
    }

    public function test_lee_una_sola_vez_registra_el_gasto_y_no_califica(): void
    {
        $this->encender();

        $proveedor = $this->proveedor();
        $documento = $this->documento($proveedor);
        $lector = $this->lectorFalso($this->lecturaEnOrden($proveedor));

        $this->leer($documento)
            ->assertOk()
            ->assertJsonPath('lectura.estado', 'lista')
            ->assertJsonPath('lectura.sugerencia', 'aprobar')
            ->assertJsonPath('lectura.fecha_emision', '2026-11-03')
            ->assertJsonPath('lectura.motivo_sugerido', null);

        // Segunda vez (otra persona que revisa): sale de lo guardado.
        $otra = $this->crearUsuarioInterno($this->empresa, 'Sistemas');
        $this->leer($documento, $otra)->assertOk()->assertJsonPath('lectura.sugerencia', 'aprobar');

        $this->assertSame(1, $lector->llamadas, 'Cada documento se paga una sola vez.');
        $this->assertSame(1, $this->consumoDeLecturas());

        // La lectura aparece en la cola, sin volver a leer.
        $this->getJson('/api/centro-aprobacion/documentos', $this->cabecerasComo($this->calidad, $this->empresa))
            ->assertOk()
            ->assertJsonPath('documentos.0.lectura.sugerencia', 'aprobar');
        $this->assertSame(1, $lector->llamadas);

        // Hana sugirió aprobar, pero el documento sigue sin calificar.
        $this->assertNull($documento->fresh()->Estado_Calificacion);

        // Al modelo no se le manda ni la identificación ni la cuenta.
        $this->assertStringNotContainsString($proveedor->Ruc, (string) $lector->ultimoPedido);
    }

    public function test_la_identificacion_se_compara_en_el_portal_y_no_se_le_cree_al_modelo(): void
    {
        $this->encender();

        $proveedor = $this->proveedor();
        $documento = $this->documento($proveedor);

        // El modelo dice que todo está bien, pero el número que leyó es otro.
        $this->lectorFalso($this->lecturaEnOrden($proveedor, ['identificacion' => '1799999999001']));

        $respuesta = $this->leer($documento)->assertOk()->assertJsonPath('lectura.sugerencia', 'revisar');

        $alertas = collect($respuesta->json('lectura.senales'))->where('estado', 'alerta')->pluck('texto')->implode(' | ');
        $this->assertStringContainsString('1799999999001', $alertas);
        $this->assertStringContainsString($proveedor->Ruc, $alertas);
    }

    public function test_la_cedula_coincide_con_el_ruc_de_la_misma_persona(): void
    {
        $this->encender();

        $proveedor = $this->proveedor(['Ruc' => '1712345678001']);
        $documento = $this->documento($proveedor);
        $this->lectorFalso($this->lecturaEnOrden($proveedor, ['identificacion' => '171234567-8']));

        $respuesta = $this->leer($documento)->assertOk()->assertJsonPath('lectura.sugerencia', 'aprobar');

        $this->assertTrue(
            collect($respuesta->json('lectura.senales'))->contains(fn ($s) => $s['estado'] === 'ok' && str_contains($s['texto'], 'identificación coincide'))
        );
    }

    public function test_el_certificado_bancario_se_contrasta_con_la_cuenta_declarada(): void
    {
        $this->encender();

        $proveedor = $this->proveedor();
        ProveedorCuentaBancaria::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Id_Banco' => Banco::firstOrFail()->Id_Banco,
            'Tipo_Cuenta' => 'AHO',
            'Nro_Cuenta' => '2200123456',
            'Fecha_Creacion' => now(),
        ]);

        $coincide = $this->documento($proveedor, 'CBANCARIO');
        $lector = $this->lectorFalso($this->lecturaEnOrden($proveedor, ['banco' => 'Banco de prueba', 'numero_cuenta' => '22-0012345-6']));
        $respuesta = $this->leer($coincide)->assertOk()->assertJsonPath('lectura.sugerencia', 'aprobar');
        $this->assertTrue(collect($respuesta->json('lectura.senales'))->contains(fn ($s) => $s['estado'] === 'ok' && str_contains($s['texto'], 'cuenta coincide')));

        // Otro proveedor, otra cuenta en el papel.
        $otro = $this->proveedor();
        ProveedorCuentaBancaria::create([
            'Id_Proveedor' => $otro->Id_Proveedor,
            'Id_Banco' => Banco::firstOrFail()->Id_Banco,
            'Tipo_Cuenta' => 'CTE',
            'Nro_Cuenta' => '3300987654',
            'Fecha_Creacion' => now(),
        ]);
        $distinta = $this->documento($otro, 'CBANCARIO');
        // Se cambia la respuesta del MISMO lector: dentro de una prueba el
        // controlador se reutiliza entre peticiones y seguiría con el anterior.
        $lector->respuesta = $this->lecturaEnOrden($otro, ['numero_cuenta' => '1111111111']);

        $respuesta = $this->leer($distinta)->assertOk()->assertJsonPath('lectura.sugerencia', 'revisar');
        $this->assertTrue(collect($respuesta->json('lectura.senales'))->contains(fn ($s) => $s['estado'] === 'alerta' && str_contains($s['texto'], '1111111111')));
    }

    public function test_propone_la_fecha_de_caducidad_que_encontro_y_la_alerta_se_va_al_registrarla(): void
    {
        $this->encender();

        $proveedor = $this->proveedor();
        $documento = $this->documento($proveedor, 'LUAE');
        $vence = now()->addMonths(8)->toDateString();
        $lector = $this->lectorFalso($this->lecturaEnOrden($proveedor, ['fecha_caducidad' => $vence]));

        $this->leer($documento)
            ->assertOk()
            ->assertJsonPath('lectura.fecha_caducidad_documento', $vence)
            ->assertJsonPath('lectura.fecha_caducidad_sugerida', $vence);

        // Quien revisa registra esa fecha: la lectura guardada se vuelve a
        // contrastar con el dato nuevo, sin leer otra vez.
        $documento->update(['Fecha_Caducidad' => $vence]);

        $respuesta = $this->leer($documento)->assertOk()->assertJsonPath('lectura.fecha_caducidad_sugerida', null);
        $this->assertTrue(collect($respuesta->json('lectura.senales'))->contains(fn ($s) => $s['estado'] === 'ok' && str_contains($s['texto'], 'Vigente hasta')));
        $this->assertSame(1, $lector->llamadas);
    }

    public function test_un_documento_vencido_segun_el_papel_nunca_se_sugiere_aprobar(): void
    {
        $this->encender();

        $proveedor = $this->proveedor();
        $documento = $this->documento($proveedor, 'LUAE');
        $vencio = now()->subMonth()->toDateString();
        $this->lectorFalso($this->lecturaEnOrden($proveedor, ['fecha_caducidad' => $vencio]));

        $this->leer($documento)
            ->assertOk()
            ->assertJsonPath('lectura.sugerencia', 'revisar')
            // Una fecha vencida no se ofrece para registrarla con un clic.
            ->assertJsonPath('lectura.fecha_caducidad_sugerida', null);
    }

    public function test_el_motivo_sugerido_solo_viaja_cuando_sugiere_rechazar_y_cabe_en_el_campo(): void
    {
        $this->encender();

        $proveedor = $this->proveedor();
        $documento = $this->documento($proveedor);
        $this->lectorFalso($this->lecturaEnOrden($proveedor, [
            'corresponde_al_tipo' => 'no',
            'tipo_detectado' => 'Planilla de servicio básico',
            'sugerencia' => 'rechazar',
            'motivo_sugerido' => str_repeat('El documento cargado no es el RUC. ', 20),
            'observaciones' => ['uno', 'dos', 'tres', 'cuatro', 'cinco', 'seis'],
        ]));

        $respuesta = $this->leer($documento)->assertOk()->assertJsonPath('lectura.sugerencia', 'rechazar');

        $this->assertLessThanOrEqual(250, mb_strlen($respuesta->json('lectura.motivo_sugerido')));
        $this->assertCount(4, $respuesta->json('lectura.observaciones'));
        $this->assertNull($documento->fresh()->Estado_Calificacion, 'Sugerir rechazar no rechaza.');
    }

    public function test_tiene_su_propio_tope_mensual_y_no_le_quita_presupuesto_al_chat(): void
    {
        $this->encender();
        config(['portal.centro_aprobacion.lectura.limite_mensual_usd' => 0.5]);

        $presupuesto = app(AsistentePresupuestoService::class);
        $chatAntes = $presupuesto->estado()['mensual']['gastado'];

        AsistenteConsumo::create([
            'Id_Usuario' => $this->calidad->Id_Usuario,
            'Id_Empresa' => $this->empresa->Id_Empresa,
            'Modelo' => 'prueba',
            'Tokens_Entrada' => 1,
            'Tokens_Salida' => 1,
            'Tokens_Cache_Escritura' => 0,
            'Tokens_Cache_Lectura' => 0,
            'Costo_Usd' => 0.75,
            'Origen' => AsistentePresupuestoService::ORIGEN_LECTURA,
            'Fecha_Creacion' => now(),
        ]);

        // El gasto en lecturas no cuenta contra el chat.
        $this->assertEqualsWithDelta($chatAntes, $presupuesto->estado()['mensual']['gastado'], 0.000001);
        $this->assertGreaterThanOrEqual(0.75, $presupuesto->gastoDeLecturasDelMes());

        $documento = $this->documento($this->proveedor());
        $lector = $this->lectorFalso($this->lecturaEnOrden($documento->proveedor));

        $this->leer($documento)->assertUnprocessable()->assertJsonValidationErrors('lectura');
        $this->assertSame(0, $lector->llamadas, 'Con el tope alcanzado no se llama al servicio.');

        $this->getJson('/api/centro-aprobacion/panorama', $this->cabecerasComo($this->calidad, $this->empresa))
            ->assertOk()
            ->assertJsonPath('lectura_asistida.habilitada', true)
            ->assertJsonPath('lectura_asistida.disponible', false);
    }

    public function test_si_el_servicio_falla_avisa_y_no_guarda_ni_cobra_nada(): void
    {
        $this->encender();

        $documento = $this->documento($this->proveedor());
        $lector = $this->lectorFalso(new \RuntimeException('sin conexión'));

        $this->leer($documento)->assertStatus(503);
        $this->assertSame(0, $this->consumoDeLecturas());

        // Al volver a intentar se llama de nuevo: el fallo no quedó guardado.
        $this->leer($documento)->assertStatus(503);
        $this->assertSame(2, $lector->llamadas);
    }

    public function test_una_respuesta_sin_datos_se_cobra_y_no_se_reintenta_en_cada_clic(): void
    {
        $this->encender();

        $documento = $this->documento($this->proveedor());
        $lector = $this->lectorFalso(null, rechazo: true);

        $this->leer($documento)->assertOk()->assertJsonPath('lectura.estado', 'sin_lectura')->assertJsonPath('lectura.sugerencia', 'revisar');
        $this->leer($documento)->assertOk()->assertJsonPath('lectura.estado', 'sin_lectura');

        $this->assertSame(1, $lector->llamadas);
        $this->assertSame(1, $this->consumoDeLecturas(), 'Se pagó aunque no sirvió: tiene que contar contra el tope.');
    }

    public function test_solo_lee_quien_califica_documentos_y_solo_los_de_su_empresa(): void
    {
        $this->encender();

        $documento = $this->documento($this->proveedor());
        $lector = $this->lectorFalso($this->lecturaEnOrden($documento->proveedor));

        $compras = $this->crearUsuarioInterno($this->empresa, 'Compras');
        [$usuarioProveedor] = $this->crearProveedorConUsuario($this->empresa);

        $this->leer($documento, $compras)->assertForbidden();
        $this->leer($documento, $usuarioProveedor)->assertForbidden();

        $otraEmpresa = $this->crearEmpresa();
        $calidadAjena = $this->crearUsuarioInterno($otraEmpresa, 'Calidad');
        $this->postJson(
            "/api/centro-aprobacion/documentos/{$documento->Id_Documento_Proveedor}/lectura",
            [],
            $this->cabecerasComo($calidadAjena, $otraEmpresa)
        )->assertNotFound();

        $this->assertSame(0, $lector->llamadas);
    }

    public function test_un_archivo_que_no_esta_o_no_es_pdf_no_se_envia(): void
    {
        $this->encender();

        $proveedor = $this->proveedor();
        $lector = $this->lectorFalso($this->lecturaEnOrden($proveedor));

        $sinArchivo = $this->documento($proveedor, 'RUC');
        Storage::disk('repositorio_proveedores')->delete($sinArchivo->archivo->Ruta_Almacenamiento);
        $this->leer($sinArchivo)->assertUnprocessable();

        $imagen = $this->documento($proveedor, 'IESS');
        $imagen->archivo->update(['Tipo_Mime' => 'image/png']);
        $this->leer($imagen)->assertUnprocessable();

        $this->assertSame(0, $lector->llamadas);
    }

    /**
     * El lector REAL, con una conexión simulada: comprueba que la petición
     * sale con la forma que el servicio espera (PDF adjunto, respuesta con
     * esquema, sin parámetros que el modelo rechaza) y que la respuesta se
     * interpreta bien. No hay red de por medio.
     */
    public function test_el_lector_real_arma_la_peticion_y_entiende_la_respuesta(): void
    {
        config(['services.anthropic.api_key' => 'clave-de-prueba', 'services.anthropic.model' => 'claude-sonnet-5-5']);

        $ficha = ['tipo_detectado' => 'RUC', 'sugerencia' => 'aprobar'];
        $enviadas = [];

        $pila = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'msg_prueba',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-5-5',
                'content' => [
                    ['type' => 'thinking', 'thinking' => '', 'signature' => 'firma'],
                    ['type' => 'text', 'text' => json_encode($ficha)],
                ],
                'stop_reason' => 'end_turn',
                'stop_sequence' => null,
                'usage' => ['input_tokens' => 4200, 'output_tokens' => 310, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
            ])),
        ]));
        $pila->push(Middleware::history($enviadas));

        $lector = new LectorDocumentosIA(new GuzzleClient(['handler' => $pila]));

        $resultado = $lector->leer(
            base64_encode('%PDF-1.4 prueba'),
            'RUC',
            'Instrucciones de prueba',
            'Lee el documento.',
            ['type' => 'object', 'properties' => ['tipo_detectado' => ['type' => 'string']], 'required' => ['tipo_detectado'], 'additionalProperties' => false],
        );

        $this->assertSame($ficha, $resultado['datos']);
        $this->assertFalse($resultado['rechazo']);
        $this->assertSame(4200, $resultado['uso']->inputTokens);
        $this->assertSame(310, $resultado['uso']->outputTokens);

        $this->assertCount(1, $enviadas, 'Una sola petición: sin reintentos automáticos.');
        $peticion = $enviadas[0]['request'];
        $cuerpo = json_decode((string) $peticion->getBody(), true);

        $this->assertStringEndsWith('/v1/messages', $peticion->getUri()->getPath());
        $this->assertSame('claude-sonnet-5-5', $cuerpo['model']);
        $this->assertSame('Instrucciones de prueba', $cuerpo['system']);
        $this->assertSame(['type' => 'adaptive'], $cuerpo['thinking']);
        $this->assertSame('low', $cuerpo['output_config']['effort']);
        $this->assertSame('json_schema', $cuerpo['output_config']['format']['type']);
        $this->assertFalse($cuerpo['output_config']['format']['schema']['additionalProperties']);
        $this->assertArrayNotHasKey('temperature', $cuerpo);
        $this->assertArrayNotHasKey('tool_choice', $cuerpo);

        $bloques = $cuerpo['messages'][0]['content'];
        $this->assertSame('document', $bloques[0]['type']);
        $this->assertSame('base64', $bloques[0]['source']['type']);
        $this->assertSame('application/pdf', $bloques[0]['source']['media_type']);
        $this->assertSame(base64_encode('%PDF-1.4 prueba'), $bloques[0]['source']['data']);
        $this->assertSame('text', $bloques[1]['type']);
    }

    public function test_el_lector_real_distingue_un_rechazo_y_una_respuesta_cortada(): void
    {
        config(['services.anthropic.api_key' => 'clave-de-prueba']);

        $respuesta = fn (string $motivo, array $contenido) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_prueba',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-5-5',
            'content' => $contenido,
            'stop_reason' => $motivo,
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 5, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
        ]));

        $lector = new LectorDocumentosIA(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([
            $respuesta('refusal', []),
            $respuesta('max_tokens', [['type' => 'text', 'text' => '{"tipo_detectado": "RU']]),
        ]))]));

        $esquema = ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];

        $rechazo = $lector->leer('JVBERg==', 'RUC', 'i', 'p', $esquema);
        $this->assertTrue($rechazo['rechazo']);
        $this->assertNull($rechazo['datos']);

        $cortada = $lector->leer('JVBERg==', 'RUC', 'i', 'p', $esquema);
        $this->assertFalse($cortada['rechazo']);
        $this->assertNull($cortada['datos'], 'Un JSON a medias no se usa.');
    }
}
