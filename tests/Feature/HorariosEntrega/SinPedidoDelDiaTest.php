<?php

namespace Tests\Feature\HorariosEntrega;

use App\Models\Empresa;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaProveedor;
use App\Modules\Horarios_Entrega\Services\HorarioEntregaService;
use App\Modules\Proveedores\Models\Proveedor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * App del Guardia (04-dic-2026, pedido del usuario): un proveedor con
 * horario pero SIN orden de compra con entrega hoy no aparece como
 * Rechazado / "No llegó", sino como "Sin orden hoy" (Sin_Pedido). Y cada
 * cita trae las bodegas de sus órdenes, para el buscador que agrupa los
 * ingresos del día por proveedor.
 *
 * Regla conservadora: solo se afirma "sin orden" si el proveedor está en
 * la copia de BC. Si no se lo encuentra, todo sigue como antes.
 */
class SinPedidoDelDiaTest extends TestCase
{
    private const DIAS = [
        0 => 'Domingo', 1 => 'Lunes', 2 => 'Martes', 3 => 'Miercoles',
        4 => 'Jueves', 5 => 'Viernes', 6 => 'Sabado',
    ];

    /** Cita de hoy a las 00:05: a cualquier hora del día ya pasó su tolerancia. */
    private function citaDeHoy(Empresa $empresa, Proveedor $proveedor, array $extra = []): HorarioEntregaProveedor
    {
        return HorarioEntregaProveedor::create([
            'Id_Empresa' => $empresa->Id_Empresa,
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Clasificacion' => 'Perecibles',
            'Dia_Entrega' => self::DIAS[now()->dayOfWeek],
            'Anden_Puerta' => 'Andén de prueba',
            'Hora_Llegada' => '00:05',
            'Tiempo_Permanencia_Min' => 5,
            'Hora_Salida' => '00:10',
            'Activo' => true,
            'Fecha_Creacion' => now(),
            ...$extra,
        ]);
    }

    /** Ficha en la copia de BC (enganchada por RUC) y, si se pide, órdenes con entrega en esas fechas. */
    private function enBc(Empresa $empresa, Proveedor $proveedor, array $entregas = []): void
    {
        $nroProveedor = 'PSP-'.Str::upper(Str::random(8));

        DB::table('BC_Ficha_Proveedor')->insert([
            'Empresa' => $empresa->Empresa_BC,
            'Fecha_Registro' => now(),
            'Nro_Proveedor' => $nroProveedor,
            'Nombre' => 'PROVEEDOR SIN PEDIDO DE PRUEBA',
            'Nro_Identificacion' => $proveedor->Ruc,
        ]);

        foreach ($entregas as [$fecha, $almacen]) {
            DB::table('BC_Cab_Pedido_Compra')->insert([
                'Empresa' => $empresa->Empresa_BC,
                'Fecha_Registro' => now(),
                'Tipo_Documento' => 'Pedido',
                'Nro_Pedido' => 'PSP-'.random_int(100000, 999999),
                'Nro_Proveedor' => $nroProveedor,
                'Nombre_Proveedor' => 'PROVEEDOR SIN PEDIDO DE PRUEBA',
                'Fecha_Recepcion_Esperada' => $fecha,
                'Fecha_Registro_BC' => now()->startOfDay(),
                'Estado_Pedido' => 'Lanzado',
                'Cod_Almacen' => $almacen,
            ]);
        }
    }

    /** @return \Illuminate\Support\Collection<int, array<string, mixed>> por id de cita */
    private function deHoy(Empresa $empresa, string $parametros = ''): \Illuminate\Support\Collection
    {
        $cabeceras = $this->cabecerasComo($this->crearUsuarioInterno($empresa, 'Guardia'), $empresa);

        return collect($this->getJson('/api/horarios-entrega/hoy'.$parametros, $cabeceras)->assertOk()->json())
            ->keyBy('id_horario_entrega_proveedor');
    }

    public function test_sin_orden_hoy_no_figura_como_rechazado(): void
    {
        $empresa = $this->crearEmpresa();
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $cita = $this->citaDeHoy($empresa, $proveedor);
        // Tiene una orden, pero para mañana.
        $this->enBc($empresa, $proveedor, [[now()->addDay()->startOfDay(), 'CD-0001']]);

        $fila = $this->deHoy($empresa)->get($cita->Id_Horario_Entrega_Proveedor);

        $this->assertNotNull($fila, 'El Guardia lo sigue viendo en Seguimiento de hoy.');
        $this->assertSame(HorarioEntregaService::ESTADO_SIN_PEDIDO, $fila['estado']);
        $this->assertFalse($fila['tiene_pedido_hoy']);
        $this->assertSame([], $fila['bodegas']);
    }

    public function test_con_orden_hoy_sigue_su_estado_normal_y_trae_las_bodegas(): void
    {
        $empresa = $this->crearEmpresa();
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $cita = $this->citaDeHoy($empresa, $proveedor);
        // Entrega hoy en dos almacenes: las dos bodegas tienen que verse.
        $this->enBc($empresa, $proveedor, [
            [now()->startOfDay(), 'CD-0002'],
            [now()->setTime(9, 30), 'CD-0001'],
        ]);

        $fila = $this->deHoy($empresa)->get($cita->Id_Horario_Entrega_Proveedor);

        $this->assertNotSame(HorarioEntregaService::ESTADO_SIN_PEDIDO, $fila['estado']);
        $this->assertSame(HorarioEntregaService::ESTADO_RECHAZADO, $fila['estado'], 'A las 00:05 ya pasó la tolerancia.');
        $this->assertTrue($fila['tiene_pedido_hoy']);
        $this->assertSame(['CD-0001', 'CD-0002'], $fila['bodegas']);
        $this->assertCount(2, $fila['pedidos_bc']);
    }

    public function test_si_no_se_lo_encuentra_en_bc_se_comporta_como_antes(): void
    {
        $empresa = $this->crearEmpresa();
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $cita = $this->citaDeHoy($empresa, $proveedor);   // sin ficha en BC

        $fila = $this->deHoy($empresa)->get($cita->Id_Horario_Entrega_Proveedor);

        $this->assertSame(HorarioEntregaService::ESTADO_RECHAZADO, $fila['estado']);
        $this->assertNull($fila['tiene_pedido_hoy']);
    }

    public function test_un_turno_fuera_de_planificacion_nunca_queda_sin_pedido(): void
    {
        $empresa = $this->crearEmpresa();
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $cita = $this->citaDeHoy($empresa, $proveedor, ['Fecha_Fuera_Planificacion' => now()->toDateString()]);
        $this->enBc($empresa, $proveedor);   // en BC, sin órdenes

        $fila = $this->deHoy($empresa)->get($cita->Id_Horario_Entrega_Proveedor);

        $this->assertNotNull($fila);
        $this->assertNotSame(HorarioEntregaService::ESTADO_SIN_PEDIDO, $fila['estado']);
    }

    public function test_el_modo_tv_no_muestra_a_los_que_no_tienen_orden_hoy(): void
    {
        $empresa = $this->crearEmpresa();
        [, $sinOrden] = $this->crearProveedorConUsuario($empresa);
        [, $conOrden] = $this->crearProveedorConUsuario($empresa);
        $citaSin = $this->citaDeHoy($empresa, $sinOrden);
        $citaCon = $this->citaDeHoy($empresa, $conOrden);
        // Los dos tienen pedido registrado hoy (pasan el filtro de 7 días),
        // pero solo uno entrega hoy.
        $this->enBc($empresa, $sinOrden, [[now()->addDays(2)->startOfDay(), 'CD-0001']]);
        $this->enBc($empresa, $conOrden, [[now()->startOfDay(), 'CD-0001']]);

        $tv = $this->deHoy($empresa, '?incluir_recibidos=1&solo_con_pedidos=1');

        $this->assertFalse($tv->has($citaSin->Id_Horario_Entrega_Proveedor));
        $this->assertTrue($tv->has($citaCon->Id_Horario_Entrega_Proveedor));
    }
}
