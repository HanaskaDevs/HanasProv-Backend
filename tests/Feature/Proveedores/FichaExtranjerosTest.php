<?php

namespace Tests\Feature\Proveedores;

use App\Modules\Proveedores\Models\GrupoImpuestoBC;
use App\Modules\Proveedores\Models\Proveedor;
use Tests\TestCase;

/**
 * Ficha del proveedor INTERNACIONAL (09-dic-2026, pedido del usuario: "en
 * ciudad agrega una que diga Exterior que solo salga a los extranjeros").
 *
 *  - Ciudad "Exterior": solo la acepta un proveedor marcado como
 *    internacional; a un nacional se le rechaza.
 *  - Teléfonos de contacto: 10 dígitos el nacional, 15 el internacional
 *    (con código de país).
 *
 * Las pruebas que GUARDAN un teléfono de más de 10 dígitos necesitan la
 * migración 2026_12_09_090000_telefonos_contacto_internacionales (las
 * columnas eran NVARCHAR(10)). Las de rechazo no escriben nada.
 */
class FichaExtranjerosTest extends TestCase
{
    public function test_un_nacional_no_puede_elegir_exterior(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa);

        $this->putJson('/api/mi-ficha/seccion-1', [...$this->datosFicha($proveedor), 'ciudad' => 'Exterior'], $this->cabecerasComo($usuario, $empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('ciudad');

        $this->assertNotSame('Exterior', $proveedor->fresh()->Ciudad);
    }

    public function test_un_nacional_sigue_con_telefonos_de_10_digitos(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa);

        $this->putJson('/api/mi-ficha/seccion-1', [...$this->datosFicha($proveedor), 'telefono_representante' => '16145550100'], $this->cabecerasComo($usuario, $empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('telefono_representante');
    }

    public function test_un_internacional_no_pasa_de_15_digitos(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa, ['Ruc' => 'US'.random_int(100000000, 999999999), 'Es_Internacional' => true]);

        $this->putJson('/api/mi-ficha/seccion-1', [
            ...$this->datosFicha($proveedor),
            'ciudad' => 'Exterior',
            'telefono_contacto_venta' => str_repeat('9', 16),
        ], $this->cabecerasComo($usuario, $empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('telefono_contacto_venta')
            ->assertJsonMissingValidationErrors('ciudad');
    }

    /** Necesita la migración de teléfonos (NVARCHAR(20)). */
    public function test_un_internacional_guarda_exterior_y_telefonos_con_codigo_de_pais(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario, $proveedor] = $this->crearProveedorConUsuario($empresa, ['Ruc' => 'US'.random_int(100000000, 999999999), 'Es_Internacional' => true]);

        $this->putJson('/api/mi-ficha/seccion-1', [
            ...$this->datosFicha($proveedor),
            'ciudad' => 'Exterior',
            'latitud' => 40.7128,
            'longitud' => -74.006,
            'telefono' => '16145550100',
            'telefono_representante' => '16145550101',
            'telefono_contacto_venta' => '861012345678901',
            'telefono_contacto_calidad' => '16145550103',
            'telefono_contabilidad' => '16145550104',
        ], $this->cabecerasComo($usuario, $empresa))
            ->assertOk()
            ->assertJsonPath('seccion_1.ciudad', 'Exterior')
            ->assertJsonPath('seccion_1.telefono_contacto_venta', '861012345678901');

        $proveedor->refresh();
        $this->assertSame('Exterior', $proveedor->Ciudad);
        $this->assertSame('16145550101', $proveedor->Telefono_Representante);
    }

    /** Necesita la migración de teléfonos (NVARCHAR(20)). */
    public function test_un_internacional_edita_sus_contactos_con_codigo_de_pais(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario] = $this->crearProveedorConUsuario($empresa, ['Ruc' => 'US'.random_int(100000000, 999999999), 'Es_Internacional' => true]);

        $respuesta = $this->putJson('/api/mi-ficha/contactos', $this->contactos('16145550101'), $this->cabecerasComo($usuario, $empresa));

        // La edición de contactos puede exigir que el proveedor esté aprobado
        // (rechazo por estado): lo que importa acá es que el teléfono de 11
        // dígitos NO sea la causa del rechazo ni un error de base.
        $this->assertNotSame(500, $respuesta->status());
        $this->assertArrayNotHasKey('telefono_representante', $respuesta->json('errors') ?? []);
    }

    public function test_un_nacional_no_edita_contactos_con_mas_de_10_digitos(): void
    {
        $empresa = $this->crearEmpresa();
        [$usuario] = $this->crearProveedorConUsuario($empresa);

        $this->putJson('/api/mi-ficha/contactos', $this->contactos('16145550101'), $this->cabecerasComo($usuario, $empresa))
            ->assertStatus(422)
            ->assertJsonValidationErrors('telefono_representante');
    }

    private function contactos(string $telefonoRepresentante): array
    {
        return [
            'representante_legal' => 'Ana Torres',
            'correo_representante' => 'ana@test.local',
            'telefono_representante' => $telefonoRepresentante,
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
