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
 * Proveedores INTERNACIONALES (04-dic-2026, pedido del usuario): se
 * registran con la identificación de su país (letras, otro largo); los
 * nacionales siguen con el RUC de 13 dígitos.
 *
 * Desde el 08-dic-2026 la marca la pone el PERSONAL INTERNO en la cuenta
 * (Usuarios externos: alta y Editar), no el proveedor: lo que él mande en
 * 'es_internacional' al activar o en su ficha se ignora.
 *
 * Requiere las migraciones 2026_12_04_090000_proveedor_internacional
 * (Proveedor.Es_Internacional), 2026_12_08_100000_identificacion_internacional_50
 * (Ruc VARCHAR(50)) y 2026_12_08_110000_usuario_es_internacional
 * (Usuario.Es_Internacional).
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
    // Activación de la cuenta (08-dic-2026: la marca la pone el personal
    // interno en la cuenta; lo que mande el proveedor se ignora)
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
            'ruc' => '12345678901',
            'razon_social' => 'NACIONAL S.A.',
        ])->assertStatus(422)->assertJsonValidationErrors('ruc');

        $this->assertSame(0, $usuario->fresh()->proveedores()->count());
    }

    public function test_un_nacional_no_puede_declararse_internacional_al_activar(): void
    {
        [$usuario, $codigo] = $this->usuarioPorActivar();

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'es_internacional' => true,
            'ruc' => 'US1234567',
            'razon_social' => 'FALSO EXTRANJERO S.A.',
        ])->assertStatus(422)->assertJsonValidationErrors('ruc');

        $this->assertSame(0, $usuario->fresh()->proveedores()->count());
    }

    public function test_validar_codigo_avisa_si_la_cuenta_es_internacional(): void
    {
        [$nacional, $codigoNacional] = $this->usuarioPorActivar();
        [$internacional, $codigoInternacional] = $this->usuarioPorActivar(internacional: true);

        $this->postJson('/api/auth/validar-codigo', ['email' => $nacional->Email, 'codigo' => $codigoNacional])
            ->assertOk()->assertJsonPath('es_internacional', false);

        $this->postJson('/api/auth/validar-codigo', ['email' => $internacional->Email, 'codigo' => $codigoInternacional])
            ->assertOk()->assertJsonPath('es_internacional', true);
    }

    public function test_un_proveedor_internacional_activa_con_su_identificacion(): void
    {
        [$usuario, $codigo] = $this->usuarioPorActivar(internacional: true);
        $identificacion = 'cn91310000'.Str::upper(Str::random(6));

        // Sin 'es_internacional' en la petición: vale la marca de la cuenta.
        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'ruc' => $identificacion,
            'razon_social' => 'SHANGHAI FOODS CO. LTD.',
        ])->assertOk();

        $proveedor = $usuario->fresh()->proveedores()->first();
        $this->assertNotNull($proveedor);
        $this->assertSame(Str::upper($identificacion), $proveedor->Ruc, 'Se guarda en mayúsculas.');
        $this->assertTrue((bool) $proveedor->Es_Internacional, 'La ficha copia la marca de la cuenta.');
    }

    /** 08-dic-2026: el tope subió de 20 a 50; esto falla si la columna sigue en VARCHAR(20). */
    public function test_una_identificacion_internacional_de_50_caracteres_se_guarda_completa(): void
    {
        [$usuario, $codigo] = $this->usuarioPorActivar(internacional: true);
        $identificacion = 'INT-'.Str::upper(Str::random(46));

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'ruc' => $identificacion,
            'razon_social' => 'IDENTIFICACION LARGA LTD.',
        ])->assertOk();

        $this->assertSame(50, strlen($identificacion));
        $this->assertSame($identificacion, $usuario->fresh()->proveedores()->first()?->Ruc);
    }

    public function test_un_internacional_con_identificacion_mal_formada_se_rechaza(): void
    {
        [$usuario, $codigo] = $this->usuarioPorActivar(internacional: true);

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'ruc' => 'AB<1>',
            'razon_social' => 'MAL FORMADO LTD.',
        ])->assertStatus(422)->assertJsonValidationErrors('ruc');

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'ruc' => str_repeat('A', 51),
            'razon_social' => 'MUY LARGO LTD.',
        ])->assertStatus(422)->assertJsonValidationErrors('ruc');
    }

    public function test_la_identificacion_internacional_repetida_se_rechaza_sin_importar_mayusculas(): void
    {
        $empresa = $this->crearEmpresa();
        $identificacion = 'US'.random_int(1000000, 9999999);
        $this->crearProveedorConUsuario($empresa, ['Ruc' => $identificacion, 'Es_Internacional' => true]);

        [$usuario, $codigo] = $this->usuarioPorActivar($empresa, internacional: true);

        $this->postJson('/api/auth/activar-cuenta', [
            ...$this->datosActivacion($usuario, $codigo),
            'ruc' => Str::lower($identificacion),
            'razon_social' => 'DUPLICADO INC.',
        ])->assertStatus(422)->assertJsonValidationErrors('ruc');
    }

    // ---------------------------------------------------------------
    // Ficha del proveedor (sección 1): siempre vale lo guardado
    // ---------------------------------------------------------------

    public function test_la_ficha_de_un_internacional_acepta_su_identificacion(): void
    {
        $empresa = $this->crearEmpresa();
        $identificacion = 'BR'.random_int(100000000000, 999999999999);
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa, ['Ruc' => $identificacion, 'Es_Internacional' => true]);

        $this->putJson('/api/mi-ficha/seccion-1', $this->datosFicha($proveedor), $this->cabecerasComo($usuario, $empresa))
            ->assertOk()
            ->assertJsonPath('seccion_1.ruc', $identificacion)
            ->assertJsonPath('seccion_1.es_internacional', true);

        // Tampoco puede volverse nacional desde la ficha.
        $this->putJson('/api/mi-ficha/seccion-1', [...$this->datosFicha($proveedor), 'es_internacional' => false], $this->cabecerasComo($usuario, $empresa))
            ->assertOk();
        $this->assertTrue((bool) $proveedor->fresh()->Es_Internacional);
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

    public function test_un_nacional_no_puede_marcarse_internacional_desde_la_ficha(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $rucOriginal = $proveedor->Ruc;

        $this->putJson('/api/mi-ficha/seccion-1', [
            ...$this->datosFicha($proveedor),
            'es_internacional' => true,
            'ruc' => 'PE'.random_int(100000000, 999999999),
        ], $this->cabecerasComo($usuario, $empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('ruc');

        $proveedor->refresh();
        $this->assertFalse((bool) $proveedor->Es_Internacional);
        $this->assertSame($rucOriginal, $proveedor->Ruc);
    }

    // ---------------------------------------------------------------
    // Usuarios externos: el personal interno pone la marca
    // ---------------------------------------------------------------

    public function test_sistemas_crea_la_cuenta_ya_marcada_como_internacional(): void
    {
        $empresa = $this->crearEmpresa();
        $sistemas = $this->crearUsuarioInterno($empresa, 'Sistemas');
        $correo = 'intl_alta_'.Str::lower(Str::random(8)).'@test.local';

        $this->postJson('/api/usuarios/externos', [
            'email' => $correo,
            'id_empresas' => [$empresa->Id_Empresa],
            'es_internacional' => true,
        ], $this->cabecerasComo($sistemas, $empresa))->assertCreated();

        $usuario = Usuario::where('Email', $correo)->firstOrFail();
        $this->assertTrue((bool) $usuario->Es_Internacional);

        $this->getJson("/api/usuarios/externos/{$usuario->Id_Usuario}", $this->cabecerasComo($sistemas, $empresa))
            ->assertOk()->assertJsonPath('es_internacional', true);
    }

    public function test_sistemas_marca_y_desmarca_la_cuenta_y_sus_fichas(): void
    {
        $empresa = $this->crearEmpresa();
        $sistemas = $this->crearUsuarioInterno($empresa, 'Sistemas');
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa);

        $this->putJson("/api/usuarios/{$usuario->Id_Usuario}/internacional", ['es_internacional' => true], $this->cabecerasComo($sistemas, $empresa))
            ->assertOk();
        $this->assertTrue((bool) $usuario->fresh()->Es_Internacional);
        $this->assertTrue((bool) $proveedor->fresh()->Es_Internacional);

        $this->putJson("/api/usuarios/{$usuario->Id_Usuario}/internacional", ['es_internacional' => false], $this->cabecerasComo($sistemas, $empresa))
            ->assertOk();
        $this->assertFalse((bool) $usuario->fresh()->Es_Internacional);
        $this->assertFalse((bool) $proveedor->fresh()->Es_Internacional);
    }

    public function test_el_proveedor_no_puede_marcarse_internacional_por_su_cuenta(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa);

        $this->putJson("/api/usuarios/{$usuario->Id_Usuario}/internacional", ['es_internacional' => true], $this->cabecerasComo($usuario, $empresa))
            ->assertForbidden();

        $this->assertFalse((bool) $usuario->fresh()->Es_Internacional);
        $this->assertFalse((bool) $proveedor->fresh()->Es_Internacional);
    }

    // ---------------------------------------------------------------
    // Ayudas
    // ---------------------------------------------------------------

    /** @return array{0: Usuario, 1: string} */
    private function usuarioPorActivar($empresa = null, bool $internacional = false): array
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
            // Lo marca el personal interno al crear la cuenta (08-dic-2026).
            'Es_Internacional' => $internacional,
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
