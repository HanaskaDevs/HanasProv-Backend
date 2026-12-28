<?php

namespace Tests\Feature\Configuraciones;

use App\Modules\Configuraciones\Models\BannerInformativo;
use App\Modules\Configuraciones\Models\Configuracion;
use App\Modules\Auth\Models\UsuarioEmpresa;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Noticias (28-dic-2026): la revista del portal, hecha con las piezas del
 * banner informativo. La ven todos los roles menos el Guardia.
 */
class NoticiasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('multimedia');

        // Mismo criterio que BannerInformativoTest: las piezas reales están
        // en la misma base; se borran dentro de la transacción del test.
        BannerInformativo::query()->delete();
    }

    private function subir(array $cabeceras, array $datos = [])
    {
        return $this->post('/api/configuraciones/banner-informativo/piezas', [
            'media' => UploadedFile::fake()->image('aviso.jpg', 800, 1000),
            ...$datos,
        ], $cabeceras);
    }

    public function test_la_pieza_nueva_entra_a_noticias_con_su_nota(): void
    {
        $empresa = $this->crearEmpresa();
        $sistemas = $this->crearUsuarioInterno($empresa, 'Sistemas');
        [$proveedor] = $this->crearProveedorConUsuario($empresa);

        $this->subir($this->cabecerasComo($sistemas, $empresa), [
            'titulo' => 'Consulta tus facturas',
            'descripcion' => 'Nueva sección del portal.',
            'noticia_categoria' => 'novedades',
            'noticia_texto' => "Primer párrafo.\n\nSegundo párrafo.",
            'noticia_fecha' => '2026-12-28',
        ])->assertSuccessful();

        $respuesta = $this->getJson('/api/noticias', $this->cabecerasComo($proveedor, $empresa));

        $respuesta->assertOk()
            ->assertJsonCount(1, 'noticias')
            ->assertJsonPath('noticias.0.titulo', 'Consulta tus facturas')
            ->assertJsonPath('noticias.0.resumen', 'Nueva sección del portal.')
            ->assertJsonPath('noticias.0.categoria', 'novedades')
            ->assertJsonPath('noticias.0.texto', "Primer párrafo.\n\nSegundo párrafo.")
            ->assertJsonPath('noticias.0.fecha', '2026-12-28');

        $this->assertContains('novedades', $respuesta->json('categorias'));
    }

    public function test_sale_aunque_este_oculta_del_aviso_y_no_si_se_saca_de_noticias(): void
    {
        $empresa = $this->crearEmpresa();
        $sistemas = $this->crearUsuarioInterno($empresa, 'Sistemas');
        $compras = $this->crearUsuarioInterno($empresa, 'Compras');
        $cab = $this->cabecerasComo($sistemas, $empresa);

        $oculta = $this->subir($cab, ['titulo' => 'Comunicado viejo'])->json('Id_Banner_Informativo');
        $fuera = $this->subir($cab, ['titulo' => 'Solo aviso'])->json('Id_Banner_Informativo');

        $this->post("/api/configuraciones/banner-informativo/piezas/{$oculta}", ['activo' => '0'], $cab)->assertSuccessful();
        $this->post("/api/configuraciones/banner-informativo/piezas/{$fuera}", ['en_noticias' => '0'], $cab)->assertSuccessful();

        $titulos = collect($this->getJson('/api/noticias', $this->cabecerasComo($compras, $empresa))->assertOk()->json('noticias'))
            ->pluck('titulo')->all();

        $this->assertContains('Comunicado viejo', $titulos);
        $this->assertNotContains('Solo aviso', $titulos);
    }

    public function test_la_mas_reciente_va_primero_y_la_marca_nuevo_vence(): void
    {
        $empresa = $this->crearEmpresa();
        $sistemas = $this->crearUsuarioInterno($empresa, 'Sistemas');
        $cab = $this->cabecerasComo($sistemas, $empresa);

        $this->subir($cab, ['titulo' => 'Vieja', 'noticia_fecha' => now()->subDays(40)->toDateString()]);
        $this->subir($cab, ['titulo' => 'Reciente', 'noticia_fecha' => now()->toDateString()]);

        $noticias = $this->getJson('/api/noticias', $cab)->assertOk()->json('noticias');

        $this->assertSame(['Reciente', 'Vieja'], array_column($noticias, 'titulo'));
        $this->assertTrue($noticias[0]['nueva']);
        $this->assertFalse($noticias[1]['nueva']);
    }

    public function test_el_guardia_no_entra_y_los_demas_roles_si(): void
    {
        $empresa = $this->crearEmpresa();
        $guardia = $this->crearUsuarioInterno($empresa, 'Guardia');

        $this->getJson('/api/noticias', $this->cabecerasComo($guardia, $empresa))->assertForbidden();

        foreach (['Sistemas', 'Admin', 'Compras', 'Calidad', 'Catálogo', 'Bodega'] as $rol) {
            $usuario = $this->crearUsuarioInterno($empresa, $rol);
            $this->getJson('/api/noticias', $this->cabecerasComo($usuario, $empresa))
                ->assertOk("El rol {$rol} debería ver Noticias.");
        }

        [$proveedor] = $this->crearProveedorConUsuario($empresa);
        $this->getJson('/api/noticias', $this->cabecerasComo($proveedor, $empresa))->assertOk();

        $this->getJson('/api/noticias')->assertUnauthorized();
    }

    public function test_un_guardia_con_otro_rol_si_la_ve(): void
    {
        $empresa = $this->crearEmpresa();
        $usuario = $this->crearUsuarioInterno($empresa, 'Guardia');

        UsuarioEmpresa::create([
            'Id_Usuario' => $usuario->Id_Usuario,
            'Id_Empresa' => $empresa->Id_Empresa,
            'Id_Rol' => $this->idRol('Calidad'),
            'Activo' => true,
            'Fecha_Creacion' => now(),
        ]);

        $this->getJson('/api/noticias', $this->cabecerasComo($usuario, $empresa))->assertOk();
    }

    public function test_el_titular_propio_de_la_nota_manda_sobre_el_del_aviso(): void
    {
        $empresa = $this->crearEmpresa();
        $sistemas = $this->crearUsuarioInterno($empresa, 'Sistemas');
        $cab = $this->cabecerasComo($sistemas, $empresa);

        $this->subir($cab, [
            'titulo' => 'Texto corto del aviso',
            'descripcion' => 'Bajada del aviso',
            'noticia_titulo' => 'Titular de la revista',
        ]);

        $this->getJson('/api/noticias', $cab)->assertOk()
            ->assertJsonPath('noticias.0.titulo', 'Titular de la revista')
            ->assertJsonPath('noticias.0.resumen', 'Bajada del aviso');
    }

    public function test_editar_solo_la_nota_no_vuelve_a_mostrar_el_aviso(): void
    {
        $empresa = $this->crearEmpresa();
        $sistemas = $this->crearUsuarioInterno($empresa, 'Sistemas');
        $cab = $this->cabecerasComo($sistemas, $empresa);

        $id = $this->subir($cab, ['titulo' => 'Aviso'])->json('Id_Banner_Informativo');
        Configuracion::establecer('banner_informativo_version', '111', $sistemas->Id_Usuario);

        $this->post("/api/configuraciones/banner-informativo/piezas/{$id}", [
            'titulo' => 'Aviso',
            'noticia_titulo' => 'Un titular para la revista',
            'noticia_resumen' => 'La bajada de la nota.',
            'noticia_categoria' => 'comunicados',
            'noticia_texto' => 'Contexto de la nota.',
        ], $cab)->assertSuccessful();

        $this->assertSame('111', Configuracion::obtener('banner_informativo_version'));
        $this->assertSame('comunicados', BannerInformativo::find($id)->Noticia_Categoria);

        // Cambiar el título del aviso sí renueva la versión.
        $this->post("/api/configuraciones/banner-informativo/piezas/{$id}", ['titulo' => 'Aviso corregido'], $cab)->assertSuccessful();
        $this->assertNotSame('111', Configuracion::obtener('banner_informativo_version'));
    }

    public function test_valida_la_categoria_y_el_largo_de_la_nota(): void
    {
        $empresa = $this->crearEmpresa();
        $sistemas = $this->crearUsuarioInterno($empresa, 'Sistemas');
        $cab = $this->cabecerasComo($sistemas, $empresa);

        $this->subir($cab, ['noticia_categoria' => 'chismes'])
            ->assertStatus(422)->assertJsonValidationErrors('noticia_categoria');

        $this->subir($cab, ['noticia_texto' => str_repeat('a', 4001)])
            ->assertStatus(422)->assertJsonValidationErrors('noticia_texto');

        $this->assertSame(0, BannerInformativo::count());
    }

    public function test_un_proveedor_no_puede_editar_las_noticias(): void
    {
        $empresa = $this->crearEmpresa();
        $sistemas = $this->crearUsuarioInterno($empresa, 'Sistemas');
        [$proveedor] = $this->crearProveedorConUsuario($empresa);

        $id = $this->subir($this->cabecerasComo($sistemas, $empresa))->json('Id_Banner_Informativo');

        $this->post("/api/configuraciones/banner-informativo/piezas/{$id}", [
            'noticia_texto' => 'Texto cambiado',
        ], $this->cabecerasComo($proveedor, $empresa))->assertForbidden();
    }
}
