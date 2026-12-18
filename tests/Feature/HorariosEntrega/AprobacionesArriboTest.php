<?php

namespace Tests\Feature\HorariosEntrega;

use App\Models\Empresa;
use App\Modules\Auth\Models\Usuario;
use App\Modules\Configuraciones\Models\Configuracion;
use App\Modules\Horarios_Entrega\Mail\SolicitudAprobacionArriboMail;
use App\Modules\Horarios_Entrega\Mail\SolicitudArriboResueltaMail;
use App\Modules\Horarios_Entrega\Models\DelegacionAprobacionArribo;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaEstadoDiario;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaProveedor;
use App\Modules\Horarios_Entrega\Models\SolicitudAprobacionArribo;
use App\Modules\Proveedores\Models\Proveedor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Aprobaciones de arribo tardío por Bodega (18-dic-2026, pedido del usuario):
 *
 *  - Perecibles las aprueba un jefe de operaciones; No perecibles y Fruver,
 *    otro. A cada uno le llega solo lo suyo y solo eso ve en la bandeja.
 *  - Si el camión trae turnos de varias clasificaciones (turnos seguidos, una
 *    sola solicitud), les llega a los dos y vale la primera respuesta: al
 *    otro se le avisa que ya está resuelta.
 *  - Cada aprobador delega por días a un supervisor (o al otro aprobador).
 *  - Calidad y la persona designada de antes (rol Admin) ya no resuelven;
 *    Sistemas sí, como respaldo.
 *
 * Todo pasa en un día de 2099 con empresa y usuarios nuevos; la configuración
 * de quién aprueba se borra al empezar (DatabaseTransactions la devuelve).
 */
class AprobacionesArriboTest extends TestCase
{
    private const DIA = '2099-03-02';

    private Empresa $empresa;

    private Usuario $guardia;

    private Usuario $perecibles;

    private Usuario $noPerecibles;

    private Usuario $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        // Ningún correo sale de las pruebas (la cola apunta a la base real).
        Notification::fake();
        Mail::fake();

        Configuracion::whereIn('Clave', [
            'arribo_aprobador_perecibles', 'arribo_aprobador_no_perecibles', 'arribo_aprobador_fruver', 'arribo_supervisores',
        ])->delete();

        Carbon::setTestNow(self::DIA . ' 06:00:00');

        $this->empresa = $this->crearEmpresa(['Empresa_BC' => 'tst' . Str::lower(Str::random(8))]);
        $this->guardia = $this->crearUsuarioInterno($this->empresa, 'Guardia');
        $this->perecibles = $this->crearUsuarioInterno($this->empresa, 'Bodega');
        $this->noPerecibles = $this->crearUsuarioInterno($this->empresa, 'Bodega');
        $this->supervisor = $this->crearUsuarioInterno($this->empresa, 'Bodega');

        config([
            'portal.minutos_atrasado_a_rechazado' => 30,
            'portal.minutos_turnos_seguidos' => 60,
            // Escritos distinto a propósito: la comparación no distingue mayúsculas ni espacios.
            'portal.aprobacion_arribo.aprobadores' => [
                'Perecibles' => ' ' . strtoupper($this->perecibles->Email) . ' ',
                'No_Perecibles' => $this->noPerecibles->Email,
                'Fruver' => $this->noPerecibles->Email,
            ],
            'portal.aprobacion_arribo.supervisores' => $this->supervisor->Email,
            'portal.aprobacion_arribo.max_dias_delegacion' => 31,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Ayudas
    // ------------------------------------------------------------------

    private function proveedor(): Proveedor
    {
        [, $proveedor] = $this->crearProveedorConUsuario($this->empresa);

        return $proveedor;
    }

    private function cita(Proveedor $proveedor, string $hora, string $clasificacion): HorarioEntregaProveedor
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
        ]);
    }

    /** El Guardia pide la aprobación a esa hora (la cita ya pasó a Rechazado). */
    private function solicitar(HorarioEntregaProveedor $cita, string $hora): SolicitudAprobacionArribo
    {
        Carbon::setTestNow(self::DIA . ' ' . $hora);

        $this->postJson("/api/horarios-entrega/{$cita->Id_Horario_Entrega_Proveedor}/solicitar-aprobacion", [], $this->cabecerasComo($this->guardia, $this->empresa))
            ->assertSuccessful();

        return SolicitudAprobacionArribo::where('Id_Horario_Entrega_Proveedor', $cita->Id_Horario_Entrega_Proveedor)
            ->whereDate('Fecha', self::DIA)
            ->latest('Id_Solicitud_Aprobacion_Arribo')
            ->firstOrFail();
    }

    private function idsPendientes(Usuario $usuario): array
    {
        return array_column(
            $this->getJson('/api/horarios-entrega/aprobaciones', $this->cabecerasComo($usuario, $this->empresa))->assertOk()->json(),
            'id_solicitud_aprobacion_arribo'
        );
    }

    private function veElItem(Usuario $usuario): bool
    {
        return (bool) $this->getJson('/api/auth/me', $this->cabecerasComo($usuario, $this->empresa))
            ->assertSuccessful()
            ->json('usuario.resuelve_aprobaciones_arribo');
    }

    private function aprobar(Usuario $usuario, SolicitudAprobacionArribo $solicitud)
    {
        return $this->postJson("/api/horarios-entrega/aprobaciones/{$solicitud->Id_Solicitud_Aprobacion_Arribo}/aprobar", [], $this->cabecerasComo($usuario, $this->empresa));
    }

    private function delegar(Usuario $como, array $datos)
    {
        return $this->postJson('/api/horarios-entrega/aprobaciones/delegaciones', $datos, $this->cabecerasComo($como, $this->empresa));
    }

    // ------------------------------------------------------------------
    // Quién la recibe y quién la ve
    // ------------------------------------------------------------------

    public function test_los_aprobadores_de_bodega_ven_el_item_y_los_demas_no(): void
    {
        $calidad = $this->crearUsuarioInterno($this->empresa, 'Calidad');
        $otroDeBodega = $this->crearUsuarioInterno($this->empresa, 'Bodega');

        $this->assertTrue($this->veElItem($this->perecibles));
        $this->assertTrue($this->veElItem($this->noPerecibles));
        $this->assertFalse($this->veElItem($calidad));
        $this->assertFalse($this->veElItem($otroDeBodega));
        // El supervisor solo los días que tenga una delegación.
        $this->assertFalse($this->veElItem($this->supervisor));
    }

    public function test_la_solicitud_le_llega_solo_al_aprobador_de_su_clasificacion(): void
    {
        $cita = $this->cita($this->proveedor(), '07:00', 'Perecibles');
        $solicitud = $this->solicitar($cita, '08:00:00');

        $this->assertSame('Perecibles', $solicitud->Clasificaciones);

        Mail::assertQueued(SolicitudAprobacionArriboMail::class, fn ($m) => $m->hasTo(strtolower($this->perecibles->Email))
            && $m->clasificaciones === 'Perecibles' && ! $m->compartida && $m->enReemplazoDe === null);
        Mail::assertNotQueued(SolicitudAprobacionArriboMail::class, fn ($m) => $m->hasTo(strtolower($this->noPerecibles->Email)));
    }

    public function test_cada_aprobador_ve_y_resuelve_solo_lo_suyo(): void
    {
        $deperecibles = $this->solicitar($this->cita($this->proveedor(), '07:00', 'Perecibles'), '08:00:00');
        $deFruver = $this->solicitar($this->cita($this->proveedor(), '07:00', 'Fruver'), '08:01:00');
        $sistemas = $this->crearUsuarioInterno($this->empresa, 'Sistemas');

        $this->assertSame([$deperecibles->Id_Solicitud_Aprobacion_Arribo], $this->idsPendientes($this->perecibles));
        $this->assertSame([$deFruver->Id_Solicitud_Aprobacion_Arribo], $this->idsPendientes($this->noPerecibles));
        $this->assertEqualsCanonicalizing(
            [$deperecibles->Id_Solicitud_Aprobacion_Arribo, $deFruver->Id_Solicitud_Aprobacion_Arribo],
            $this->idsPendientes($sistemas)
        );

        // La de Perecibles no la puede aprobar el de No perecibles / Fruver.
        $this->aprobar($this->noPerecibles, $deperecibles)->assertForbidden();
        $this->assertSame('Pendiente', $deperecibles->fresh()->Estado);

        $this->aprobar($this->perecibles, $deperecibles)->assertOk();
        $this->assertSame('Aprobada', $deperecibles->fresh()->Estado);
    }

    public function test_calidad_y_admin_ya_no_entran_a_la_bandeja(): void
    {
        $this->getJson('/api/horarios-entrega/aprobaciones', $this->cabecerasComo($this->crearUsuarioInterno($this->empresa, 'Calidad'), $this->empresa))
            ->assertForbidden();
        $this->getJson('/api/horarios-entrega/aprobaciones', $this->cabecerasComo($this->crearUsuarioInterno($this->empresa, 'Admin'), $this->empresa))
            ->assertForbidden();
    }

    public function test_la_bandeja_solo_muestra_las_de_hoy(): void
    {
        $cita = $this->cita($this->proveedor(), '07:00', 'Perecibles');
        $deHoy = $this->solicitar($cita, '08:00:00');

        $deAyer = SolicitudAprobacionArribo::create([
            'Id_Horario_Entrega_Proveedor' => $cita->Id_Horario_Entrega_Proveedor,
            'Fecha' => Carbon::parse(self::DIA)->subDay()->toDateString(),
            'Solicitado_Por' => $this->guardia->Id_Usuario,
            'Fecha_Solicitud' => Carbon::parse(self::DIA)->subDay(),
            'Estado' => 'Pendiente',
        ]);

        $ids = $this->idsPendientes($this->perecibles);
        $this->assertContains($deHoy->Id_Solicitud_Aprobacion_Arribo, $ids);
        $this->assertNotContains($deAyer->Id_Solicitud_Aprobacion_Arribo, $ids);
        $this->assertSame('Pendiente', $deAyer->fresh()->Estado);
    }

    // ------------------------------------------------------------------
    // Camión con varias clasificaciones
    // ------------------------------------------------------------------

    public function test_con_perecibles_y_no_perecibles_le_llega_a_los_dos_y_vale_la_primera_respuesta(): void
    {
        $proveedor = $this->proveedor();
        $primero = $this->cita($proveedor, '09:30', 'Perecibles');
        $segundo = $this->cita($proveedor, '10:30', 'No_Perecibles');

        $solicitud = $this->solicitar($primero, '11:01:00');

        $this->assertSame('Perecibles,No_Perecibles', $solicitud->Clasificaciones);
        foreach ([$this->perecibles, $this->noPerecibles] as $aprobador) {
            Mail::assertQueued(SolicitudAprobacionArriboMail::class, fn ($m) => $m->hasTo(strtolower($aprobador->Email))
                && $m->compartida && $m->clasificaciones === 'Perecibles y No perecibles');
        }

        $this->assertContains($solicitud->Id_Solicitud_Aprobacion_Arribo, $this->idsPendientes($this->perecibles));
        $this->assertContains($solicitud->Id_Solicitud_Aprobacion_Arribo, $this->idsPendientes($this->noPerecibles));

        // Aprueba el de No perecibles: ya pasa, con el arribo en los dos turnos.
        Carbon::setTestNow(self::DIA . ' 11:05:00');
        $this->aprobar($this->noPerecibles, $solicitud)->assertOk();

        foreach ([$primero, $segundo] as $cita) {
            $this->assertNotNull(HorarioEntregaEstadoDiario::where('Id_Horario_Entrega_Proveedor', $cita->Id_Horario_Entrega_Proveedor)
                ->whereDate('Fecha', self::DIA)->value('Hora_Arribo_Real'));
        }

        // Al de Perecibles se le avisa y ya no la tiene por resolver.
        Mail::assertQueued(SolicitudArriboResueltaMail::class, fn ($m) => $m->hasTo(strtolower($this->perecibles->Email)) && $m->aprobada);
        Mail::assertNotQueued(SolicitudArriboResueltaMail::class, fn ($m) => $m->hasTo(strtolower($this->noPerecibles->Email)));
        $this->assertNotContains($solicitud->Id_Solicitud_Aprobacion_Arribo, $this->idsPendientes($this->perecibles));

        $resueltas = $this->getJson('/api/horarios-entrega/aprobaciones/resueltas', $this->cabecerasComo($this->perecibles, $this->empresa))
            ->assertOk()->json();
        $this->assertSame('Aprobada', $resueltas[0]['estado']);
        $this->assertSame($this->noPerecibles->Nombre_Completo, $resueltas[0]['resuelto_por']);

        // Si igual intenta aprobarla o rechazarla: "ya la aprobó X".
        $this->aprobar($this->perecibles, $solicitud)
            ->assertStatus(422)
            ->assertJsonFragment(['Ya la aprobó ' . $this->noPerecibles->Nombre_Completo . ' a las 11:05. No tienes que hacer nada.']);
        $this->postJson("/api/horarios-entrega/aprobaciones/{$solicitud->Id_Solicitud_Aprobacion_Arribo}/rechazar", [], $this->cabecerasComo($this->perecibles, $this->empresa))
            ->assertStatus(422);

        $this->assertSame((int) $this->noPerecibles->Id_Usuario, (int) $solicitud->fresh()->Resuelto_Por);
    }

    // ------------------------------------------------------------------
    // Delegación
    // ------------------------------------------------------------------

    public function test_con_delegacion_le_llega_al_supervisor_y_puede_aprobar_ese_dia(): void
    {
        $this->delegar($this->perecibles, [
            'id_usuario_delegado' => $this->supervisor->Id_Usuario,
            'desde' => self::DIA,
            'hasta' => self::DIA,
        ])->assertCreated();

        $this->assertTrue($this->veElItem($this->supervisor));

        $solicitud = $this->solicitar($this->cita($this->proveedor(), '07:00', 'Perecibles'), '08:00:00');

        Mail::assertQueued(SolicitudAprobacionArriboMail::class, fn ($m) => $m->hasTo(strtolower($this->supervisor->Email))
            && $m->hasCc(strtolower($this->perecibles->Email))
            && $m->enReemplazoDe === $this->perecibles->Nombre_Completo);

        $pendientes = $this->getJson('/api/horarios-entrega/aprobaciones', $this->cabecerasComo($this->supervisor, $this->empresa))->assertOk()->json();
        $this->assertSame([$this->perecibles->Nombre_Completo], $pendientes[0]['en_reemplazo_de']);

        $this->aprobar($this->supervisor, $solicitud)->assertOk();
        $this->assertSame((int) $this->supervisor->Id_Usuario, (int) $solicitud->fresh()->Resuelto_Por);

        // El titular (que iba en copia) recibe el "ya está aprobada".
        Mail::assertQueued(SolicitudArriboResueltaMail::class, fn ($m) => $m->hasTo(strtolower($this->perecibles->Email)));

        // Al día siguiente la delegación ya no vale.
        Carbon::setTestNow(Carbon::parse(self::DIA)->addDay()->setTime(8, 0));
        $this->assertFalse($this->veElItem($this->supervisor));
        $this->getJson('/api/horarios-entrega/aprobaciones', $this->cabecerasComo($this->supervisor, $this->empresa))->assertForbidden();
    }

    public function test_solo_se_delega_a_un_supervisor_o_al_otro_aprobador(): void
    {
        $cualquiera = $this->crearUsuarioInterno($this->empresa, 'Bodega');

        $this->delegar($this->perecibles, ['id_usuario_delegado' => $cualquiera->Id_Usuario, 'desde' => self::DIA, 'hasta' => self::DIA])
            ->assertStatus(422)->assertJsonValidationErrors('id_usuario_delegado');

        $this->delegar($this->perecibles, ['id_usuario_delegado' => $this->perecibles->Id_Usuario, 'desde' => self::DIA, 'hasta' => self::DIA])
            ->assertStatus(422)->assertJsonValidationErrors('id_usuario_delegado');

        // Un día que ya pasó, o más largo que el tope.
        $this->delegar($this->perecibles, ['id_usuario_delegado' => $this->supervisor->Id_Usuario, 'desde' => '2099-03-01', 'hasta' => self::DIA])
            ->assertStatus(422)->assertJsonValidationErrors('desde');
        $this->delegar($this->perecibles, ['id_usuario_delegado' => $this->supervisor->Id_Usuario, 'desde' => self::DIA, 'hasta' => '2099-05-02'])
            ->assertStatus(422)->assertJsonValidationErrors('hasta');

        // Al otro aprobador sí.
        $this->delegar($this->perecibles, ['id_usuario_delegado' => $this->noPerecibles->Id_Usuario, 'desde' => self::DIA, 'hasta' => '2099-03-03'])
            ->assertCreated();

        // Quien no aprueba nada no tiene qué delegar.
        $this->delegar($cualquiera, ['id_usuario_delegado' => $this->supervisor->Id_Usuario, 'desde' => self::DIA, 'hasta' => self::DIA])
            ->assertStatus(422);

        // Y un titular no delega lo de otro.
        $this->delegar($this->perecibles, [
            'id_usuario_titular' => $this->noPerecibles->Id_Usuario,
            'id_usuario_delegado' => $this->supervisor->Id_Usuario,
            'desde' => self::DIA,
            'hasta' => self::DIA,
        ])->assertForbidden();
    }

    public function test_quitar_la_delegacion_le_quita_el_permiso(): void
    {
        $id = $this->delegar($this->perecibles, ['id_usuario_delegado' => $this->supervisor->Id_Usuario, 'desde' => self::DIA, 'hasta' => self::DIA])
            ->assertCreated()->json('id_delegacion');

        $this->assertTrue($this->veElItem($this->supervisor));

        // El supervisor no puede quitarla; el titular sí.
        $this->deleteJson("/api/horarios-entrega/aprobaciones/delegaciones/{$id}", [], $this->cabecerasComo($this->supervisor, $this->empresa))
            ->assertForbidden();
        $this->deleteJson("/api/horarios-entrega/aprobaciones/delegaciones/{$id}", [], $this->cabecerasComo($this->perecibles, $this->empresa))
            ->assertOk();

        $this->assertNotNull(DelegacionAprobacionArribo::find($id)->Fecha_Anulacion);
        $this->assertFalse($this->veElItem($this->supervisor));
    }

    public function test_sistemas_delega_en_nombre_de_un_aprobador(): void
    {
        $sistemas = $this->crearUsuarioInterno($this->empresa, 'Sistemas');

        $this->delegar($sistemas, [
            'id_usuario_titular' => $this->noPerecibles->Id_Usuario,
            'id_usuario_delegado' => $this->supervisor->Id_Usuario,
            'desde' => self::DIA,
            'hasta' => self::DIA,
        ])->assertCreated();

        $panel = $this->getJson('/api/horarios-entrega/aprobaciones/delegaciones', $this->cabecerasComo($this->noPerecibles, $this->empresa))
            ->assertOk()->json();
        $this->assertSame(['No_Perecibles', 'Fruver'], $panel['mis_clasificaciones']);
        $this->assertCount(1, $panel['delegaciones']);
        $this->assertTrue($panel['delegaciones'][0]['vigente_hoy']);
    }

    // ------------------------------------------------------------------
    // Quién aprueba (Sistemas)
    // ------------------------------------------------------------------

    public function test_solo_sistemas_cambia_quien_aprueba(): void
    {
        $sistemas = $this->crearUsuarioInterno($this->empresa, 'Sistemas');
        $nuevo = $this->crearUsuarioInterno($this->empresa, 'Bodega');

        $datos = [
            'aprobadores' => [
                'Perecibles' => $nuevo->Email,
                'No_Perecibles' => $this->noPerecibles->Email,
                'Fruver' => $this->noPerecibles->Email,
            ],
            'supervisores' => [$this->supervisor->Email, 'sin.cuenta@hanaska.test'],
        ];

        $this->putJson('/api/horarios-entrega/aprobaciones/configuracion', $datos, $this->cabecerasComo($this->perecibles, $this->empresa))
            ->assertForbidden();

        $respuesta = $this->putJson('/api/horarios-entrega/aprobaciones/configuracion', $datos, $this->cabecerasComo($sistemas, $this->empresa))
            ->assertOk()->json();

        $supervisores = collect($respuesta['supervisores'])->keyBy('correo');
        $this->assertTrue($supervisores[strtolower($this->supervisor->Email)]['tiene_cuenta']);
        $this->assertFalse($supervisores['sin.cuenta@hanaska.test']['tiene_cuenta']);

        // Lo guardado manda sobre config/portal.php.
        $this->assertTrue($this->veElItem($nuevo));
        $this->assertFalse($this->veElItem($this->perecibles));
    }
}
