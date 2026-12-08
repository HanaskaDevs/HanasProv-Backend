<?php

namespace Tests\Feature\Proveedores;

use App\Models\Rol;
use App\Modules\Auth\Models\CodigoActivacion;
use App\Modules\Auth\Models\Usuario;
use App\Modules\Auth\Models\UsuarioEmpresa;
use App\Modules\Proveedores\Models\GrupoImpuestoBC;
use App\Modules\Proveedores\Models\Proveedor;
use App\Shared\IdentificacionProveedor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Proveedores INTERNACIONALES (04-dic-2026, pedido del usuario): con la
 * casilla "proveedor internacional" se registran con la identificación de
 * su país (letras, otro largo). Sin la casilla, el RUC sigue exigiendo 13
 * dígitos como siempre.
 *
 * Requiere la migración 2026_12_04_090000_proveedor_internacional
 * (Proveedor.Es_Internacional) y la 2026_12_08_100000_identificacion_internacional_50
 * (Ruc VARCHAR(50)).
 */
class ProveedorInternacionalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();          // la activación tiene throttle
        Notification::fake();
    }

    // ---------------------------------------------------------------
    // La regla compartida
    // ---------------------------------------------------------------

    public function test_la_regla_nacional_sigue_igual(): void
    {
        $this->assertTrue(IdentificacionProveedor::esValida('1790012345001', false));
        $this->assertFalse(IdentificacionProveedor::esValida('179001234500', false), '12 dígitos');
        $this->assertFalse(IdentificacionProveedor::esValida('17900123450011', false), '14 dígitos');
        $this->assertFalse(IdentificacionProveedor::esValida('17900123450AB', false), 'letras');
        $this->assertFalse(IdentificacionProveedor::esValida('', false));
    }

    public function test_la_regla_internacional_acepta_letras_y_otros_largos(): void
    {
        foreach (['12345', 'AB123', '91310000MA1FL8XQ3P', '12-3456789', 'B12345678', str_repeat('9', 20), str_repeat('9', 50), '1790012345001'] as $valido) {
            $this->assertTrue(IdentificacionProveedor::esValida($valido, true), $valido);
        }

        foreach (['1234', str_repeat('9', 51), '-ABC12', 'ABC12-', 'AB 123', "AB'123", 'ÑANDU123', ''] as $invalido) {
            $this->assertFalse(IdentificacionProveedor::esValida($invalido, true), $invalido);
        }

        $this->assertSame('AB-123', IdentificacionProveedor::normalizar(' ab-1 23 ', true));
        $this->assertSame('1790012345001', IdentificacionProveedor::normalizar(' 1790012345001 ', false));
    }

    // ---------------------------------------------------------------
    // Activación de la cuenta
    // ---------------------------------------------------------------

    public function test_un_proveedor_nacional_sigue_necesitando_13_digitos(): void
    {
        [$usuario, $codigo] = $this->usuarioPorActivar();

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'ruc' => 'AB12345CD',
            'razon_social' => 'NACIONAL S.A.',
        ])->assertStatus(422)->assertJsonValidationErrors('ruc');

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'es_internacional' => false,
            'ruc' => '12345678901',
            'razon_social' => 'NACIONAL S.A.',
        ])->assertStatus(422)->assertJsonValidationErrors('ruc');

        $this->assertSame(0, $usuario->fresh()->proveedores()->count());
    }

    public function test_un_proveedor_internacional_activa_con_su_identificacion(): void
    {
        [$usuario, $codigo] = $this->usuarioPorActivar();
        $identificacion = 'cn91310000'.Str::upper(Str::random(6));

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'es_internacional' => true,
            'ruc' => $identificacion,
            'razon_social' => 'SHANGHAI FOODS CO. LTD.',
        ])->assertOk();

        $proveedor = $usuario->fresh()->proveedores()->first();
        $this->assertNotNull($proveedor);
        $this->assertSame(Str::upper($identificacion), $proveedor->Ruc, 'Se guarda en mayúsculas.');
        $this->assertTrue((bool) $proveedor->Es_Internacional);
    }

    /** 08-dic-2026: el tope subió de 20 a 50; esto falla si la columna sigue en VARCHAR(20). */
    public function test_una_identificacion_internacional_de_50_caracteres_se_guarda_completa(): void
    {
        [$usuario, $codigo] = $this->usuarioPorActivar();
        $identificacion = 'INT-'.Str::upper(Str::random(46));

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'es_internacional' => true,
            'ruc' => $identificacion,
            'razon_social' => 'IDENTIFICACION LARGA LTD.',
        ])->assertOk();

        $this->assertSame(50, strlen($identificacion));
        $this->assertSame($identificacion, $usuario->fresh()->proveedores()->first()?->Ruc);
    }

    public function test_un_internacional_con_identificacion_mal_formada_se_rechaza(): void
    {
        [$usuario, $codigo] = $this->usuarioPorActivar();

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'es_internacional' => true,
            'ruc' => 'AB<1>',
            'razon_social' => 'MAL FORMADO LTD.',
        ])->assertStatus(422)->assertJsonValidationErrors('ruc');

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'es_internacional' => true,
            'ruc' => str_repeat('A', 51),
            'razon_social' => 'MUY LARGO LTD.',
        ])->assertStatus(422)->assertJsonValidationErrors('ruc');
    }

    public function test_la_identificacion_internacional_repetida_se_rechaza_sin_importar_mayusculas(): void
    {
        $empresa = $this->crearEmpresa();
        $identificacion = 'US'.random_int(1000000, 9999999);
        $this->crearProveedorConUsuario($empresa, ['Ruc' => $identificacion, 'Es_Internacional' => true]);

        [$usuario, $codigo] = $this->usuarioPorActivar($empresa);

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'es_internacional' => true,
            'ruc' => Str::lower($identificacion),
            'razon_social' => 'DUPLICADO INC.',
        ])->assertStatus(422)->assertJsonValidationErrors('ruc');
    }

    // ---------------------------------------------------------------
    // Ficha del proveedor (sección 1)
    // ---------------------------------------------------------------

    public function test_la_ficha_de_un_internacional_acepta_su_identificacion_aunque_la_app_no_mande_la_casilla(): void
    {
        $empresa = $this->crearEmpresa();
        $identificacion = 'BR'.random_int(100000000000, 999999999999);
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa, ['Ruc' => $identificacion, 'Es_Internacional' => true]);

        // Sin 'es_internacional': una app vieja. Vale lo guardado.
        $this->putJson('/api/mi-ficha/seccion-1', $this->datosFicha($proveedor), $this->cabecerasComo($usuario, $empresa))
            ->assertOk()
            ->assertJsonPath('seccion_1.ruc', $identificacion)
            ->assertJsonPath('seccion_1.es_internacional', true);

        $this->assertTrue((bool) $proveedor->fresh()->Es_Internacional, 'No se vuelve nacional por no mandar la casilla.');
    }

    public function test_la_ficha_de_un_nacional_sigue_exigiendo_13_digitos(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa);

        $this->putJson('/api/mi-ficha/seccion-1', [...$this->datosFicha($proveedor), 'ruc' => 'ABC1234567890'], $this->cabecerasComo($usuario, $empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('ruc');

        $this->putJson('/api/mi-ficha/seccion-1', $this->datosFicha($proveedor), $this->cabecerasComo($usuario, $empresa))
            ->assertOk()
            ->assertJsonPath('seccion_1.es_internacional', false);
    }

    public function test_desde_la_ficha_se_puede_marcar_como_internacional(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $identificacion = 'PE'.random_int(100000000, 999999999);

        $this->putJson('/api/mi-ficha/seccion-1', [
            ...$this->datosFicha($proveedor),
            'es_internacional' => true,
            'ruc' => $identificacion,
        ], $this->cabecerasComo($usuario, $empresa))->assertOk();

        $proveedor->refresh();
        $this->assertTrue((bool) $proveedor->Es_Internacional);
        $this->assertSame($identificacion, $proveedor->Ruc);
    }

    // ---------------------------------------------------------------
    // Ayudas
    // ---------------------------------------------------------------

    /** @return array{0: Usuario, 1: string} */
    private function usuarioPorActivar($empresa = null): array
    {
        $empresa ??= $this->crearEmpresa();

        $usuario = Usuario::create([
            'Email' => 'intl_'.Str::lower(Str::random(10)).'@test.local',
            'Password_Hash' => Hash::make(Str::random(40)),
            'Nombre_Completo' => 'pendiente',
            'Tipo_Usuario' => 'Proveedor',
            'Requiere_Cambio_Password' => true,
            'Activo' => true,
            'Fecha_Creacion' => now(),
        ]);

        UsuarioEmpresa::create([
            'Id_Usuario' => $usuario->Id_Usuario,
            'Id_Empresa' => $empresa->Id_Empresa,
            'Id_Rol' => Rol::where('Nombre_Rol', 'Proveedor')->value('Id_Rol'),
            'Activo' => true,
            'Fecha_Creacion' => now(),
        ]);

        $codigo = 'TEST-'.random_int(1000, 9999);
        CodigoActivacion::create([
            'Email' => $usuario->Email,
            'Tipo' => 'Bienvenida',
            'Codigo' => $codigo,
            'Fecha_Expiracion' => now()->addMinutes(20),
            'Usado' => false,
            'Fecha_Creacion' => now(),
        ]);

        return [$usuario->fresh(), $codigo];
    }

    private function datosActivacion(Usuario $usuario, string $codigo): array
    {
        return [
            'email' => $usuario->Email,
            'codigo' => $codigo,
            'password_nueva' => 'Segura#2026',
            'password_nueva_confirmation' => 'Segura#2026',
            'nombre_completo' => 'Wei Zhang',
            'cargo' => 'Gerente',
            'telefono' => '8613800138000',
        ];
    }

    private function datosFicha(Proveedor $proveedor): array
    {
        return [
            'ruc' => $proveedor->Ruc,
            'clase_contribuyente' => GrupoImpuestoBC::where('Activo', 1)->value('Codigo'),
            'razon_social' => $proveedor->Razon_Social,
            'nombre_comercial' => 'Comercial Test',
            'email' => $proveedor->Email,
            'telefono' => '022345678',
            'direccion' => 'Av. Siempre Viva 123',
            'ciudad' => 'Quito',
            'latitud' => -0.18,
            'longitud' => -78.46,
            'representante_legal' => 'Ana Torres',
            'correo_representante' => 'ana@test.local',
            'telefono_representante' => '0991111111',
            'contacto_venta' => 'Luis Vega',
            'correo_venta' => 'ventas@test.local',
            'telefono_contacto_venta' => '0992222222',
            'contacto_calidad' => 'Sara Ruiz',
            'correo_calidad' => 'calidad@test.local',
            'telefono_contacto_calidad' => '0993333333',
            'contacto_contabilidad' => 'Jose Paz',
            'correo_contabilidad' => 'conta@test.local',
            'telefono_contabilidad' => '0994444444',
        ];
    }
}
