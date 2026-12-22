<?php

namespace Tests\Feature\HorariosEntrega;

use App\Models\Empresa;
use App\Modules\Auth\Models\Usuario;
use App\Modules\Horarios_Entrega\Models\HistorialHorarioProveedor;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaEstadoDiario;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaProveedor;
use App\Modules\Horarios_Entrega\Services\HistorialHorarioProveedorService as Historial;
use App\Modules\Proveedores\Models\Proveedor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Salida del proveedor marcada por el Guardia (22-dic-2026, pedido del
 * usuario: "que el guardia también marque la salida de los proveedores").
 *
 * Reglas del diseño aprobado: solo con arribo registrado; un bloque de
 * turnos seguidos tiene una sola salida; se deshace el mismo día; la hora es
 * la del momento. En Seguimiento de hoy el proveedor sigue a la vista hasta
 * que se marca su salida, aunque ya esté Recibido. El historial guarda
 * Hora_Salida y Tiempo_En_Planta, y el reporte los muestra.
 *
 * Todo pasa en días de 2099 con empresa y proveedores nuevos: no se cruza
 * con datos reales. DatabaseTransactions deshace todo al terminar.
 */
class SalidaProveedorTest extends TestCase
{
    private const DIA = '2099-03-02';

    private Empresa $empresa;

    private Usuario $guardia;

    protected function setUp(): void
    {
        parent::setUp();
        // Ningún correo sale de las pruebas (el arribo avisa a Calidad).
        Notification::fake();
        Mail::fake();
        config([
            'portal.minutos_atrasado_a_rechazado' => 30,
            'portal.minutos_turnos_seguidos' => 60,
        ]);
        $this->empresa = $this->crearEmpresa(['Empresa_BC' => 'tst' . Str::lower(Str::random(8))]);
        $this->guardia = $this->crearUsuarioInterno($this->empresa, 'Guardia');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function proveedor(): Proveedor
    {
        [, $proveedor] = $this->crearProveedorConUsuario($this->empresa);

        return $proveedor;
    }

    private function cita(Proveedor $proveedor, string $hora, string $clasificacion = 'Perecibles', ?Empresa $empresa = null): HorarioEntregaProveedor
    {
        $dias = [0 => 'Domingo', 1 => 'Lunes', 2 => 'Martes', 3 => 'Miercoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sabado'];

        return HorarioEntregaProveedor::create([
            'Id_Empresa' => ($empresa ?? $this->empresa)->Id_Empresa,
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Clasificacion' => $clasificacion,
            'Dia_Entrega' => $dias[Carbon::parse(self::DIA)->dayOfWeek],
            'Anden_Puerta' => 'A',
            'Hora_Llegada' => $hora,
            'Activo' => 1,
            'Fecha_Creacion' => '2099-01-01T00:00:00',
        ]);
    }

    /** POST a una acción de la cita a esa hora del DIA. */
    private function accion(HorarioEntregaProveedor $cita, string $accion, string $hora, ?Usuario $quien = null): TestResponse
    {
        Carbon::setTestNow(self::DIA . " {$hora}");

        return $this->postJson(
            "/api/horarios-entrega/{$cita->Id_Horario_Entrega_Proveedor}/{$accion}",
            [],
            $this->cabecerasComo($quien ?? $this->guardia, $this->empresa)
        );
    }

    private function estadoDiario(HorarioEntregaProveedor $cita): ?HorarioEntregaEstadoDiario
    {
        return HorarioEntregaEstadoDiario::where('Id_Horario_Entrega_Proveedor', $cita->Id_Horario_Entrega_Proveedor)
            ->whereDate('Fecha', self::DIA)
            ->first();
    }

    /** La lista de hoy de Seguimiento (sin recibidos) o con todo (buscador / Modo TV). */
    private function hoy(string $hora, bool $incluirRecibidos = false): \Illuminate\Support\Collection
    {
        Carbon::setTestNow(self::DIA . " {$hora}");
        $url = '/api/horarios-entrega/hoy' . ($incluirRecibidos ? '?incluir_recibidos=1' : '');

        return collect($this->getJson($url, $this->cabecerasComo($this->guardia, $this->empresa))->assertOk()->json())
            ->keyBy('id_horario_entrega_proveedor');
    }

    public function test_marca_la_salida_despues_del_arribo_y_guarda_quien(): void
    {
        $cita = $this->cita($this->proveedor(), '09:30');

        $this->accion($cita, 'marcar-arribo', '09:35:00')->assertOk();
        $this->accion($cita, 'marcar-salida', '11:05:30')
            ->assertOk()
            ->assertJsonPath('hora_salida_real', '11:05')
            ->assertJsonPath('hora_arribo_real', '09:35');

        $estado = $this->estadoDiario($cita);
        $this->assertSame(self::DIA . ' 11:05:30', $estado->Hora_Salida_Real->format('Y-m-d H:i:s'));
        $this->assertSame((int) $this->guardia->Id_Usuario, (int) $estado->Marcado_Salida_Por);
        // El arribo no se toca.
        $this->assertSame('09:35:00', $estado->Hora_Arribo_Real->format('H:i:s'));
    }

    public function test_sin_arribo_no_se_marca_la_salida(): void
    {
        $cita = $this->cita($this->proveedor(), '09:30');

        $this->accion($cita, 'marcar-salida', '09:40:00')
            ->assertStatus(422)
            ->assertJsonPath('errors.horario.0', 'Este proveedor todavía no tiene el arribo registrado hoy: primero se marca la llegada.');

        // Tampoco deja una fila vacía.
        $this->assertNull($this->estadoDiario($cita));
    }

    public function test_la_salida_no_se_marca_dos_veces(): void
    {
        $cita = $this->cita($this->proveedor(), '09:30');
        $this->accion($cita, 'marcar-arribo', '09:35:00')->assertOk();
        $this->accion($cita, 'marcar-salida', '11:00:00')->assertOk();

        $this->accion($cita, 'marcar-salida', '11:20:00')
            ->assertStatus(422)
            ->assertJsonPath('errors.horario.0', 'La salida de este proveedor ya se marcó hoy, a las 11:00.');

        $this->assertSame('11:00:00', $this->estadoDiario($cita)->Hora_Salida_Real->format('H:i:s'));
    }

    public function test_un_bloque_de_turnos_seguidos_tiene_una_sola_salida(): void
    {
        $proveedor = $this->proveedor();
        $primero = $this->cita($proveedor, '09:30', 'Perecibles');
        $segundo = $this->cita($proveedor, '10:30', 'No_Perecibles');
        $suelto = $this->cita($proveedor, '15:30', 'Fruver');

        // El arribo queda en los dos turnos del bloque (03-dic-2026).
        $this->accion($primero, 'marcar-arribo', '09:35:00')->assertOk();

        // La salida se marca desde el turno hermano y queda en los dos.
        $this->accion($segundo, 'marcar-salida', '11:40:00')->assertOk();

        $this->assertSame('11:40:00', $this->estadoDiario($primero)->Hora_Salida_Real->format('H:i:s'));
        $this->assertSame('11:40:00', $this->estadoDiario($segundo)->Hora_Salida_Real->format('H:i:s'));
        $this->assertNull($this->estadoDiario($suelto));

        // Desde el otro turno ya figura marcada.
        $this->accion($primero, 'marcar-salida', '11:45:00')->assertStatus(422);
    }

    public function test_se_deshace_el_mismo_dia_y_se_vuelve_a_marcar(): void
    {
        $proveedor = $this->proveedor();
        $primero = $this->cita($proveedor, '09:30', 'Perecibles');
        $segundo = $this->cita($proveedor, '10:30', 'No_Perecibles');

        $this->accion($primero, 'marcar-arribo', '09:35:00')->assertOk();
        $this->accion($primero, 'marcar-salida', '10:00:00')->assertOk();

        // Se marcó por error: se deshace en los dos turnos del bloque.
        $this->accion($segundo, 'deshacer-salida', '10:02:00')
            ->assertOk()
            ->assertJsonPath('hora_salida_real', null);

        $this->assertNull($this->estadoDiario($primero)->Hora_Salida_Real);
        $this->assertNull($this->estadoDiario($segundo)->Hora_Salida_Real);
        $this->assertNull($this->estadoDiario($primero)->Marcado_Salida_Por);
        $this->assertNotNull($this->estadoDiario($primero)->Hora_Arribo_Real);

        // Cuando se va de verdad, se marca con la hora de ese momento.
        $this->accion($primero, 'marcar-salida', '12:15:00')
            ->assertOk()
            ->assertJsonPath('hora_salida_real', '12:15');
        $this->assertSame('12:15:00', $this->estadoDiario($segundo)->Hora_Salida_Real->format('H:i:s'));
    }

    public function test_deshacer_sin_salida_marcada_da_422(): void
    {
        $cita = $this->cita($this->proveedor(), '09:30');
        $this->accion($cita, 'marcar-arribo', '09:35:00')->assertOk();

        $this->accion($cita, 'deshacer-salida', '10:00:00')
            ->assertStatus(422)
            ->assertJsonPath('errors.horario.0', 'Este proveedor no tiene la salida marcada hoy.');
    }

    public function test_solo_guardia_calidad_y_sistemas_marcan_la_salida(): void
    {
        $cita = $this->cita($this->proveedor(), '09:30');
        $this->accion($cita, 'marcar-arribo', '09:35:00')->assertOk();

        if (! DB::table('Rol')->where('Nombre_Rol', 'Bodega')->exists()) {
            DB::table('Rol')->insert([
                'Nombre_Rol' => 'Bodega', 'Descripcion' => 'Prueba', 'Activo' => true, 'Fecha_Creacion' => now(),
            ]);
        }

        foreach (['Compras', 'Admin', 'Bodega'] as $rol) {
            $usuario = $this->crearUsuarioInterno($this->empresa, $rol);
            $this->accion($cita, 'marcar-salida', '10:00:00', $usuario)->assertStatus(403);
            $this->accion($cita, 'deshacer-salida', '10:00:00', $usuario)->assertStatus(403);
        }

        $this->assertNull($this->estadoDiario($cita)->Hora_Salida_Real);

        $calidad = $this->crearUsuarioInterno($this->empresa, 'Calidad');
        $this->accion($cita, 'marcar-salida', '10:05:00', $calidad)->assertOk();
    }

    public function test_no_se_marca_la_salida_de_otra_empresa(): void
    {
        $otra = $this->crearEmpresa(['Empresa_BC' => 'tst' . Str::lower(Str::random(8))]);
        [, $proveedorAjeno] = $this->crearProveedorConUsuario($otra);
        $ajena = $this->cita($proveedorAjeno, '09:30', 'Perecibles', $otra);

        $this->accion($ajena, 'marcar-salida', '10:00:00')->assertStatus(403);
    }

    public function test_seguimiento_muestra_al_recibido_hasta_que_sale(): void
    {
        $cita = $this->cita($this->proveedor(), '09:30');
        $this->accion($cita, 'marcar-arribo', '09:35:00')->assertOk();

        // Bodega lo recibió (lo pone el job de bodega).
        $this->estadoDiario($cita)->forceFill([
            'Hora_Recepcion_Real' => Carbon::parse(self::DIA . ' 10:00:00'),
            'Hora_Entregado_Real' => Carbon::parse(self::DIA . ' 10:30:00'),
        ])->save();

        // Antes del 22-dic un Recibido desaparecía; ahora sigue hasta la salida.
        $fila = $this->hoy('10:40:00')->get($cita->Id_Horario_Entrega_Proveedor);
        $this->assertNotNull($fila);
        $this->assertSame('Recibido', $fila['estado']);
        $this->assertNull($fila['hora_salida_real']);

        $this->accion($cita, 'marcar-salida', '10:45:00')->assertOk();

        // Con la salida marcada sale de la lista del Guardia...
        $this->assertFalse($this->hoy('10:50:00')->has($cita->Id_Horario_Entrega_Proveedor));
        // ...pero el buscador (y el Modo TV), que piden todo, lo siguen viendo.
        $this->assertSame('10:45', $this->hoy('10:50:00', true)->get($cita->Id_Horario_Entrega_Proveedor)['hora_salida_real']);
    }

    public function test_quien_salio_antes_de_que_lo_reciban_tambien_sale_de_la_lista(): void
    {
        $cita = $this->cita($this->proveedor(), '09:30');
        $this->accion($cita, 'marcar-arribo', '09:35:00')->assertOk();
        $this->accion($cita, 'marcar-salida', '10:20:00')->assertOk();

        $this->assertFalse($this->hoy('10:30:00')->has($cita->Id_Horario_Entrega_Proveedor));
        $this->assertSame('Arribo', $this->hoy('10:30:00', true)->get($cita->Id_Horario_Entrega_Proveedor)['estado']);
    }

    public function test_el_historial_guarda_la_salida_y_el_tiempo_en_planta(): void
    {
        $proveedor = $this->proveedor();
        $primero = $this->cita($proveedor, '09:30', 'Perecibles');
        $segundo = $this->cita($proveedor, '10:30', 'No_Perecibles');
        $sinSalida = $this->cita($this->proveedor(), '12:00', 'Fruver');

        $this->accion($primero, 'marcar-arribo', '09:35:00')->assertOk();
        $this->accion($primero, 'marcar-salida', '11:05:30')->assertOk();
        $this->accion($sinSalida, 'marcar-arribo', '12:01:00')->assertOk();

        Carbon::setTestNow(self::DIA . ' 18:00');
        app(Historial::class)->procesarDia(Carbon::parse(self::DIA), Historial::MODO_HOY);

        foreach ([$primero, $segundo] as $cita) {
            $fila = HistorialHorarioProveedor::where('Id_Horario', $cita->Id_Horario_Entrega_Proveedor)->whereDate('Fecha', self::DIA)->first();
            $this->assertSame('11:05:30', substr((string) $fila->Hora_Salida, 0, 8), "Turno {$cita->Hora_Llegada}");
            $this->assertSame('01:30:30', substr((string) $fila->Tiempo_En_Planta, 0, 8), "Turno {$cita->Hora_Llegada}");
        }

        $fila = HistorialHorarioProveedor::where('Id_Horario', $sinSalida->Id_Horario_Entrega_Proveedor)->whereDate('Fecha', self::DIA)->first();
        $this->assertNull($fila->Hora_Salida);
        $this->assertNull($fila->Tiempo_En_Planta);
    }

    public function test_el_reporte_muestra_salida_tiempo_en_planta_y_sin_salida(): void
    {
        $proveedor = $this->proveedor();
        $horario = $this->cita($proveedor, '09:00');
        $compras = $this->crearUsuarioInterno($this->empresa, 'Compras');

        $entrega = fn (string $fecha, string $arribo, ?string $salida) => HorarioEntregaEstadoDiario::create([
            'Id_Horario_Entrega_Proveedor' => $horario->Id_Horario_Entrega_Proveedor,
            'Fecha' => $fecha,
            'Hora_Arribo_Real' => Carbon::parse("{$fecha} {$arribo}"),
            'Hora_Salida_Real' => $salida ? Carbon::parse("{$fecha} {$salida}") : null,
            'Fecha_Creacion' => now(),
        ]);

        $entrega('2099-03-02', '09:00:00', '10:30:00'); // 90 min en planta
        $entrega('2099-03-03', '09:00:00', '09:30:00'); // 30 min en planta
        $entrega('2099-03-04', '09:00:00', null);       // se fue sin que marcaran la salida
        $entrega('2099-03-05', '09:00:00', null);       // hoy: puede seguir adentro

        Carbon::setTestNow('2099-03-05 12:00:00');
        $datos = $this->getJson('/api/reportes/historial-proveedores?desde=2099-03-01&hasta=2099-03-05', $this->cabecerasComo($compras, $this->empresa))
            ->assertOk()
            ->json();

        $this->assertSame('2099-03-02', $datos['salidas_desde']);

        $porFecha = collect($datos['entregas'])->keyBy('fecha');
        $this->assertSame('10:30', $porFecha['2099-03-02']['hora_salida_real']);
        $this->assertSame(5400, $porFecha['2099-03-02']['segundos_en_planta']);
        $this->assertNull($porFecha['2099-03-04']['hora_salida_real']);
        $this->assertNull($porFecha['2099-03-04']['segundos_en_planta']);

        $resumen = collect($datos['por_proveedor'])->firstWhere('id_proveedor', $proveedor->Id_Proveedor);
        $this->assertSame(60, $resumen['en_planta_promedio']);
        $this->assertSame(1, $resumen['sin_salida_marcada']);
    }

    public function test_sin_salidas_en_la_empresa_no_cuenta_sin_salida(): void
    {
        $proveedor = $this->proveedor();
        $horario = $this->cita($proveedor, '09:00');
        $compras = $this->crearUsuarioInterno($this->empresa, 'Compras');

        HorarioEntregaEstadoDiario::create([
            'Id_Horario_Entrega_Proveedor' => $horario->Id_Horario_Entrega_Proveedor,
            'Fecha' => '2099-03-02',
            'Hora_Arribo_Real' => Carbon::parse('2099-03-02 09:00:00'),
            'Fecha_Creacion' => now(),
        ]);

        Carbon::setTestNow('2099-03-05 12:00:00');
        $datos = $this->getJson('/api/reportes/historial-proveedores?desde=2099-03-01&hasta=2099-03-05', $this->cabecerasComo($compras, $this->empresa))
            ->assertOk()
            ->json();

        // Antes de que existiera la salida, las entregas no son "sin salida".
        $this->assertNull($datos['salidas_desde']);
        $resumen = collect($datos['por_proveedor'])->firstWhere('id_proveedor', $proveedor->Id_Proveedor);
        $this->assertNull($resumen['sin_salida_marcada']);
        $this->assertNull($resumen['en_planta_promedio']);
    }
}
