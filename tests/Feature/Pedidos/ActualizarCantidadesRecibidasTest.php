<?php

namespace Tests\Feature\Pedidos;

use App\Models\Empresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Cantidad recibida de las líneas de pedido desde el Fill Rate de BC
 * (29-dic-2026). Antes solo se miraban los pedidos registrados en los últimos
 * 5 días, y una recepción que BC informaba después dejaba el pedido en 0 %
 * para siempre (caso CP-PD-0000033353: registrado el 23-oct, informado el
 * 2-nov). Ahora cuenta el último dato del Fill Rate, sin importar la fecha.
 *
 * Todas las corridas van con --empresa: sin eso el UPDATE tocaría también las
 * líneas reales de la base y las dejaría bloqueadas mientras dura la prueba.
 */
class ActualizarCantidadesRecibidasTest extends TestCase
{
    private Empresa $empresa;

    private string $empresaBc;

    private int $idProveedor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresaBc = 'TST'.Str::upper(Str::random(6));
        $this->empresa = $this->crearEmpresa(['Empresa_BC' => $this->empresaBc]);
        [, $proveedor] = $this->crearProveedorConUsuario($this->empresa);
        $this->idProveedor = $proveedor->Id_Proveedor;
    }

    /** Pedido de una línea en el portal; devuelve [Nro_Pedido, Id_Detalle]. */
    private function pedido(int $diasAtras, float $cantidad, float $recibida, string $estado = 'Cerrado'): array
    {
        $nro = 'PC-'.Str::upper(Str::random(10));

        $idPedido = DB::table('Pedido_Compra')->insertGetId([
            'Id_Empresa' => $this->empresa->Id_Empresa,
            'Id_Proveedor' => $this->idProveedor,
            'Nro_Pedido' => $nro,
            'Fecha_Registro_BC' => now()->subDays($diasAtras)->toDateString(),
            'Fecha_Sincronizacion' => now(),
            'Activo' => 1,
            'Estado' => $estado,
        ]);

        $idDetalle = DB::table('Detalle_Pedido_Compra')->insertGetId([
            'Id_Pedido_Compra' => $idPedido,
            'Nro_Linea' => 10000,
            'Codigo_Producto' => 'PRD-TEST',
            'Descripcion' => 'Producto de prueba',
            'Cantidad' => $cantidad,
            'Cantidad_Recibida' => $recibida,
        ]);

        return [$nro, $idDetalle];
    }

    private function fillRate(string $nro, float $recibida, ?string $empresaBc = null): void
    {
        DB::table('BC_Pedido_Compra_Fill_Rate')->insert([
            'Empresa' => $empresaBc ?? $this->empresaBc,
            'Fecha_Registro' => now(),
            'Nro_Documento' => $nro,
            'Nro_Linea' => 10000,
            'Cantidad_Original' => 90,
            'Cantidad_Recibida' => $recibida,
        ]);
    }

    private function recibida(int $idDetalle): ?float
    {
        $valor = DB::table('Detalle_Pedido_Compra')->where('Id_Detalle_Pedido_Compra', $idDetalle)->value('Cantidad_Recibida');

        return $valor === null ? null : (float) $valor;
    }

    private function correr(array $opciones = []): void
    {
        $this->artisan('pedidos:actualizar-cantidades-recibidas', ['--empresa' => $this->empresa->Id_Empresa, ...$opciones])
            ->assertSuccessful();
    }

    public function test_un_pedido_viejo_toma_lo_que_bc_informo_despues(): void
    {
        // El caso real: pedido de hace 67 días, cerrado, BC informó todo recibido.
        [$nro, $idDetalle] = $this->pedido(67, 90, 0);
        $this->fillRate($nro, 90);

        $this->correr();

        $this->assertSame(90.0, $this->recibida($idDetalle));
    }

    public function test_si_bc_no_informo_nada_la_linea_no_se_toca(): void
    {
        [, $idDetalle] = $this->pedido(3, 50, 7);

        $this->correr();

        $this->assertSame(7.0, $this->recibida($idDetalle));
    }

    public function test_simular_no_escribe(): void
    {
        [$nro, $idDetalle] = $this->pedido(30, 90, 0);
        $this->fillRate($nro, 90);

        $this->artisan('pedidos:actualizar-cantidades-recibidas', ['--empresa' => $this->empresa->Id_Empresa, '--simular' => true])
            ->expectsOutputToContain('cambiarían 1 línea(s) de 1 pedido(s)')
            ->assertSuccessful();

        $this->assertSame(0.0, $this->recibida($idDetalle));
    }

    public function test_los_decimales_de_bc_se_redondean_y_no_se_reescriben_cada_vez(): void
    {
        [$nro, $idDetalle] = $this->pedido(2, 20, 0);
        $this->fillRate($nro, 12.3456789);

        $this->correr();
        $this->assertSame(12.35, $this->recibida($idDetalle));

        // Segunda corrida: ya está al día, no debe quedar nada por cambiar.
        $this->artisan('pedidos:actualizar-cantidades-recibidas', ['--empresa' => $this->empresa->Id_Empresa, '--simular' => true])
            ->expectsOutputToContain('cambiarían 0 línea(s)')
            ->assertSuccessful();
    }

    public function test_el_fill_rate_de_otra_empresa_no_cuenta(): void
    {
        [$nro, $idDetalle] = $this->pedido(10, 90, 0);
        $this->fillRate($nro, 90, 'OTRA'.Str::upper(Str::random(5)));

        $this->correr();

        $this->assertSame(0.0, $this->recibida($idDetalle));
    }
}
