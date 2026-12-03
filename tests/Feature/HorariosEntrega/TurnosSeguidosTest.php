<?php

namespace Tests\Feature\HorariosEntrega;

use App\Models\Empresa;
use App\Modules\Auth\Models\Usuario;
use App\Modules\Horarios_Entrega\Models\HistorialHorarioProveedor;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaEstadoDiario;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaProveedor;
use App\Modules\Horarios_Entrega\Models\SolicitudAprobacionArribo;
use App\Modules\Horarios_Entrega\Services\HistorialHorarioProveedorService as Historial;
use App\Modules\Horarios_Entrega\Services\TurnosSeguidos;
use App\Modules\Proveedores\Models\Proveedor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Turnos seguidos (03-dic-2026, pedido del usuario): dos turnos del mismo
 * proveedor el mismo día con 1 hora o menos entre llegadas son un bloque.
 * Con 9:30 y 10:30: a las 9:30 los dos A tiempo, a las 10:10 los dos
 * Atrasado, a las 11:00 los dos Rechazado (aprobación como siempre). 9:30 y
 * 15:30 siguen cada uno por su lado.
 *
 * Todo pasa en un día de 2099 con proveedores y empresa nuevos: no se cruza
 * con datos reales. DatabaseTransactions deshace todo al terminar.
 */
class TurnosSeguidosTest extends TestCase
{
    private const DIA = '2099-03-02';

    private Empresa $empresa;

    private Usuario $guardia;

    protected function setUp(): void
    {
        parent::setUp();
        // Ningún correo sale de las pruebas (la cola apunta a la base real).
        Notification::fake();
        Mail::fake();
        config([
            'portal.minutos_atrasado_a_rechazado' => 30,
            'portal.minutos_turnos_seguidos' => 60,
            'portal.email_aprobacion_arribo' => 'turnos-seguidos@hanaska.test',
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

    private function cita(Proveedor $proveedor, string $hora, string $clasificacion = 'Perecibles', array $extra = []): HorarioEntregaProveedor
    {
        $dias = [0 => 'Domingo', 1 => 'Lunes', 2 => 'Martes', 3 => 'Miercoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sabado'];

        return HorarioEntregaProveedor::create([
            'Id_Empresa' => $this->empresa->Id_Empresa,
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Clasificacion' => $clasificacion,
            'Dia_Entrega' => $dias[Carbon::parse(self::DIA)->dayOfWeek],
            'Anden_Puerta' => 'A',
            'Hora_Llegada' => $hora,
            'Activo' => 1,
            'Fecha_Creacion' => '2099-01-01T00:00:00',
            ...$extra,
        ]);
    }

    /** Estado de cada cita en la lista de hoy (todas las clasificaciones). */
    private function estados(string $hora, HorarioEntregaProveedor ...$citas): array
    {
        Carbon::setTestNow(self::DIA . " {$hora}");

        $filas = collect($this->getJson('/api/horarios-entrega/hoy', $this->cabecerasComo($this->guardia, $this->empresa))->assertOk()->json())
            ->keyBy('id_horario_entrega_proveedor');

        return array_map(fn (HorarioEntregaProveedor $c) => $filas[$c->Id_Horario_Entrega_Proveedor]['estado'] ?? null, $citas);
    }

    private function arribo(HorarioEntregaProveedor $cita): ?string
    {
        return HorarioEntregaEstadoDiario::where('Id_Horario_Entrega_Proveedor', $cita->Id_Horario_Entrega_Proveedor)
            ->whereDate('Fecha', self::DIA)
            ->value('Hora_Arribo_Real');
    }

    public function test_dos_turnos_seguidos_cambian_de_estado_juntos(): void
    {
        $proveedor = $this->proveedor();
        $primero = $this->cita($proveedor, '09:30', 'Perecibles');
        $segundo = $this->cita($proveedor, '10:30', 'No_Perecibles');

        $this->assertSame(['Programado', 'Programado'], $this->estados('09:30:00', $primero, $segundo));
        // Margen de puntualidad: hasta 10 min completos sigue sin estar atrasado.
        $this->assertSame(['Programado', 'Programado'], $this->estados('09:40:59', $primero, $segundo));
        $this->assertSame(['Atrasado', 'Atrasado'], $this->estados('09:41:00', $primero, $segundo));
        // 40 min después del primero: solo con su hora sería Rechazado.
        $this->assertSame(['Atrasado', 'Atrasado'], $this->estados('10:10:00', $primero, $segundo));
        $this->assertSame(['Atrasado', 'Atrasado'], $this->estados('10:59:59', $primero, $segundo));
        // 30 min después del último.
        $this->assertSame(['Rechazado', 'Rechazado'], $this->estados('11:00:00', $primero, $segundo));
    }

    public function test_turnos_separados_van_cada_uno_por_su_lado(): void
    {
        $proveedor = $this->proveedor();
        $manana = $this->cita($proveedor, '09:30');
        $tarde = $this->cita($proveedor, '15:30', 'No_Perecibles');

        $this->assertSame(['Rechazado', 'Programado'], $this->estados('10:10:00', $manana, $tarde));
    }

    public function test_un_hora_justa_entre_llegadas_es_seguido_y_mas_no(): void
    {
        $proveedor = $this->proveedor();
        $a = $this->cita($proveedor, '08:00');
        $b = $this->cita($proveedor, '09:00', 'No_Perecibles');
        $c = $this->cita($proveedor, '10:01', 'Fruver');

        $bloques = TurnosSeguidos::agrupar(collect([$a, $b, $c]));

        $this->assertSame([$a->Id_Horario_Entrega_Proveedor, $b->Id_Horario_Entrega_Proveedor], $bloques[$a->Id_Horario_Entrega_Proveedor]['ids']);
        $this->assertSame(['08:00', '09:00'], [$bloques[$b->Id_Horario_Entrega_Proveedor]['inicio'], $bloques[$b->Id_Horario_Entrega_Proveedor]['ultimo']]);
        $this->assertSame([$c->Id_Horario_Entrega_Proveedor], $bloques[$c->Id_Horario_Entrega_Proveedor]['ids']);
    }

    public function test_se_encadenan_y_no_se_juntan_con_otro_proveedor_ni_con_fuera_de_planificacion(): void
    {
        $proveedor = $this->proveedor();
        $a = $this->cita($proveedor, '09:00');
        $b = $this->cita($proveedor, '09:45', 'No_Perecibles');
        $c = $this->cita($proveedor, '10:30', 'Fruver');
        $otro = $this->cita($this->proveedor(), '09:30');
        $fueraDePlan = $this->cita($proveedor, '09:20', 'Perecibles', ['Fecha_Fuera_Planificacion' => self::DIA]);

        $bloques = TurnosSeguidos::agrupar(collect([$a, $b, $c, $otro, $fueraDePlan]));

        $this->assertCount(3, $bloques[$a->Id_Horario_Entrega_Proveedor]['ids']);
        $this->assertSame('10:30', $bloques[$a->Id_Horario_Entrega_Proveedor]['ultimo']);
        $this->assertSame([$otro->Id_Horario_Entrega_Proveedor], $bloques[$otro->Id_Horario_Entrega_Proveedor]['ids']);
        $this->assertSame([$fueraDePlan->Id_Horario_Entrega_Proveedor], $bloques[$fueraDePlan->Id_Horario_Entrega_Proveedor]['ids']);
    }

    public function test_el_arribo_se_marca_en_todos_los_turnos_del_bloque(): void
    {
        $proveedor = $this->proveedor();
        $primero = $this->cita($proveedor, '09:30');
        $segundo = $this->cita($proveedor, '10:30', 'No_Perecibles');
        $suelto = $this->cita($proveedor, '15:30', 'Fruver');

        Carbon::setTestNow(self::DIA . ' 10:10:00');
        $this->postJson("/api/horarios-entrega/{$primero->Id_Horario_Entrega_Proveedor}/marcar-arribo", [], $this->cabecerasComo($this->guardia, $this->empresa))
            ->assertOk()
            ->assertJsonPath('estado', 'Arribo');

        $this->assertNotNull($this->arribo($primero));
        $this->assertNotNull($this->arribo($segundo));
        $this->assertNull($this->arribo($suelto));
        $this->assertSame(['Arribo', 'Arribo', 'Programado'], $this->estados('10:11:00', $primero, $segundo, $suelto));

        // El turno hermano ya quedó marcado.
        Carbon::setTestNow(self::DIA . ' 10:12:00');
        $this->postJson("/api/horarios-entrega/{$segundo->Id_Horario_Entrega_Proveedor}/marcar-arribo", [], $this->cabecerasComo($this->guardia, $this->empresa))
            ->assertStatus(422);
    }

    public function test_pasada_la_tolerancia_del_ultimo_se_pide_una_sola_aprobacion_para_el_bloque(): void
    {
        $proveedor = $this->proveedor();
        $primero = $this->cita($proveedor, '09:30');
        $segundo = $this->cita($proveedor, '10:30', 'No_Perecibles');
        Carbon::setTestNow(self::DIA . ' 11:00:00');
        $this->postJson("/api/horarios-entrega/{$segundo->Id_Horario_Entrega_Proveedor}/marcar-arribo", [], $this->cabecerasComo($this->guardia, $this->empresa))
            ->assertStatus(422)
            ->assertJsonFragment(['Este horario ya pasó a Rechazado (más de 30 min de atraso después del último turno seguido, el de las 10:30). Envía una solicitud de aprobación en su lugar.']);

        $this->postJson("/api/horarios-entrega/{$primero->Id_Horario_Entrega_Proveedor}/solicitar-aprobacion", [], $this->cabecerasComo($this->guardia, $this->empresa))->assertSuccessful();
        // Desde el turno hermano ya no: la solicitud es del bloque.
        $this->postJson("/api/horarios-entrega/{$segundo->Id_Horario_Entrega_Proveedor}/solicitar-aprobacion", [], $this->cabecerasComo($this->guardia, $this->empresa))->assertStatus(422);

        $filas = collect($this->getJson('/api/horarios-entrega/hoy', $this->cabecerasComo($this->guardia, $this->empresa))->json())->keyBy('id_horario_entrega_proveedor');
        $this->assertTrue($filas[$primero->Id_Horario_Entrega_Proveedor]['tiene_solicitud_pendiente']);
        $this->assertTrue($filas[$segundo->Id_Horario_Entrega_Proveedor]['tiene_solicitud_pendiente']);

        $solicitud = SolicitudAprobacionArribo::where('Id_Horario_Entrega_Proveedor', $primero->Id_Horario_Entrega_Proveedor)->firstOrFail();
        $calidad = $this->crearUsuarioInterno($this->empresa, 'Calidad');
        Carbon::setTestNow(self::DIA . ' 11:05:00');
        $this->postJson("/api/horarios-entrega/aprobaciones/{$solicitud->Id_Solicitud_Aprobacion_Arribo}/aprobar", [], $this->cabecerasComo($calidad, $this->empresa))
            ->assertSuccessful();

        $this->assertNotNull($this->arribo($primero));
        $this->assertNotNull($this->arribo($segundo));
        $this->assertSame(['Arribo', 'Arribo'], $this->estados('11:06:00', $primero, $segundo));
    }

    // ------------------------------------------------------------------
    // Historial_Horario_Proveedor
    // ------------------------------------------------------------------

    /** Ficha en BC y un pedido con entrega ese día: así las citas entran al historial. */
    private function conPedidoEnBc(Proveedor $proveedor): void
    {
        $empresaBc = trim($this->empresa->Empresa_BC);
        $codigo = 'PROV-' . Str::upper(Str::random(6));

        DB::table('BC_Ficha_Proveedor')->insert([
            'Empresa' => $empresaBc,
            'Fecha_Registro' => now()->format('Y-m-d\TH:i:s'),
            'Nro_Proveedor' => $codigo,
            'Nombre' => $proveedor->Razon_Social,
            'Nro_Identificacion' => $proveedor->Ruc,
            'Bloqueado' => ' ',
        ]);

        DB::table('BC_Cab_Pedido_Compra')->insert([
            'Empresa' => $empresaBc,
            'Fecha_Registro' => now()->format('Y-m-d\TH:i:s'),
            'Tipo_Documento' => 'Order',
            'Nro_Pedido' => 'PED-' . Str::upper(Str::random(8)),
            'Nro_Proveedor' => $codigo,
            'Fecha_Recepcion_Esperada' => self::DIA . 'T00:00:00',
            'Estado_Pedido' => 'Released',
        ]);
    }

    private function filaHistorial(HorarioEntregaProveedor $cita): HistorialHorarioProveedor
    {
        return HistorialHorarioProveedor::where('Id_Horario', $cita->Id_Horario_Entrega_Proveedor)->where('Fecha', self::DIA)->firstOrFail();
    }

    /** Un bloque 9:30 + 10:30 con la llegada marcada SOLO en el primero (como quedaban antes del 03-dic). */
    private function bloqueConLlegada(string $llegada): array
    {
        $proveedor = $this->proveedor();
        $this->conPedidoEnBc($proveedor);
        $primero = $this->cita($proveedor, '09:30');
        $segundo = $this->cita($proveedor, '10:30', 'No_Perecibles');

        HorarioEntregaEstadoDiario::create([
            'Id_Horario_Entrega_Proveedor' => $primero->Id_Horario_Entrega_Proveedor,
            'Fecha' => self::DIA,
            'Hora_Arribo_Real' => self::DIA . "T{$llegada}",
            'Fecha_Creacion' => now(),
        ]);

        return [$primero, $segundo];
    }

    public function test_historial_puntualidad_del_bloque(): void
    {
        $casos = [
            '09:30:00' => ['A tiempo', 0],
            '10:10:00' => ['Atrasado', 40],
            '10:59:00' => ['Atrasado', 89],
            '11:00:00' => ['Fuera de plazo', 90],
        ];

        $bloques = [];
        foreach (array_keys($casos) as $llegada) {
            $bloques[$llegada] = $this->bloqueConLlegada($llegada);
        }

        Carbon::setTestNow(self::DIA . ' 18:00');
        app(Historial::class)->procesarDia(Carbon::parse(self::DIA), Historial::MODO_HOY);

        foreach ($casos as $llegada => [$puntualidad, $minutos]) {
            foreach ($bloques[$llegada] as $cita) {
                $fila = $this->filaHistorial($cita);
                $this->assertSame($puntualidad, $fila->Puntualidad, "Llegada {$llegada}, turno {$cita->Hora_Llegada}");
                $this->assertSame($minutos, (int) $fila->Min_Atraso, "Llegada {$llegada}, turno {$cita->Hora_Llegada}");
                $this->assertSame('Arribo', $fila->Estado);
                $this->assertSame(1, (int) $fila->Llego);
            }
        }
    }

    public function test_historial_la_solicitud_del_bloque_vale_para_los_dos(): void
    {
        $proveedor = $this->proveedor();
        $this->conPedidoEnBc($proveedor);
        $primero = $this->cita($proveedor, '09:30');
        $segundo = $this->cita($proveedor, '10:30', 'No_Perecibles');

        SolicitudAprobacionArribo::create([
            'Id_Horario_Entrega_Proveedor' => $primero->Id_Horario_Entrega_Proveedor,
            'Fecha' => self::DIA,
            'Solicitado_Por' => $this->guardia->Id_Usuario,
            'Fecha_Solicitud' => self::DIA . 'T11:20:00',
            'Estado' => 'Pendiente',
        ]);

        Carbon::setTestNow(Carbon::parse(self::DIA)->addDay()->setTime(8, 0));
        app(Historial::class)->procesarDia(Carbon::parse(self::DIA), Historial::MODO_RECONSTRUIR);

        foreach ([$primero, $segundo] as $cita) {
            $fila = $this->filaHistorial($cita);
            $this->assertSame('Fuera de plazo', $fila->Puntualidad);
            $this->assertSame('Por aprobar', $fila->Estado);
            $this->assertSame('Pendiente', $fila->Aprobacion);
        }
    }

    /**
     * Caso real (30-nov, antes de la regla): el turno de las 9:00 llegó solo
     * a las 9:19 y el de las 9:30 entró a las 13:03 con una aprobación. El de
     * las 9:00 no se queda con la "Aprobada" del hermano.
     */
    public function test_historial_un_turno_que_llego_por_su_cuenta_no_toma_la_aprobacion_del_hermano(): void
    {
        $proveedor = $this->proveedor();
        $this->conPedidoEnBc($proveedor);
        $primero = $this->cita($proveedor, '09:00');
        $segundo = $this->cita($proveedor, '09:30', 'No_Perecibles');

        foreach ([[$primero, '09:19:53'], [$segundo, '13:03:39']] as [$cita, $hora]) {
            HorarioEntregaEstadoDiario::create([
                'Id_Horario_Entrega_Proveedor' => $cita->Id_Horario_Entrega_Proveedor,
                'Fecha' => self::DIA,
                'Hora_Arribo_Real' => self::DIA . "T{$hora}",
                'Fecha_Creacion' => now(),
            ]);
        }

        SolicitudAprobacionArribo::create([
            'Id_Horario_Entrega_Proveedor' => $segundo->Id_Horario_Entrega_Proveedor,
            'Fecha' => self::DIA,
            'Solicitado_Por' => $this->guardia->Id_Usuario,
            'Fecha_Solicitud' => self::DIA . 'T13:03:39',
            'Estado' => 'Aprobada',
        ]);

        Carbon::setTestNow(Carbon::parse(self::DIA)->addDay()->setTime(8, 0));
        app(Historial::class)->procesarDia(Carbon::parse(self::DIA), Historial::MODO_RECONSTRUIR);

        $fila = $this->filaHistorial($primero);
        $this->assertSame('Atrasado', $fila->Puntualidad);
        $this->assertNull($fila->Aprobacion);

        $fila = $this->filaHistorial($segundo);
        $this->assertSame('Fuera de plazo', $fila->Puntualidad);
        $this->assertSame('Aprobada', $fila->Aprobacion);
    }

    /** Un turno sin marca propia toma la llegada del hermano con su recepción y su cierre. */
    public function test_historial_el_turno_sin_marca_toma_la_entrega_del_hermano(): void
    {
        $proveedor = $this->proveedor();
        $this->conPedidoEnBc($proveedor);
        $primero = $this->cita($proveedor, '08:30');
        $segundo = $this->cita($proveedor, '09:15', 'No_Perecibles');

        HorarioEntregaEstadoDiario::create([
            'Id_Horario_Entrega_Proveedor' => $primero->Id_Horario_Entrega_Proveedor,
            'Fecha' => self::DIA,
            'Hora_Arribo_Real' => self::DIA . 'T08:25:00',
            'Hora_Recepcion_Real' => self::DIA . 'T08:40:00',
            'Hora_Entregado_Real' => self::DIA . 'T09:10:00',
            'Fecha_Creacion' => now(),
        ]);

        Carbon::setTestNow(Carbon::parse(self::DIA)->addDay()->setTime(8, 0));
        app(Historial::class)->procesarDia(Carbon::parse(self::DIA), Historial::MODO_RECONSTRUIR);

        $fila = $this->filaHistorial($segundo);
        $this->assertSame('A tiempo', $fila->Puntualidad);
        $this->assertSame('Recibido', $fila->Estado);
        $this->assertSame('08:25:00', substr($fila->Hora_Arribo, 0, 8));
        $this->assertSame(30, (int) $fila->Min_Descarga);
    }
}
