<?php

namespace Tests\Feature\Documentos;

use App\Modules\Documentos_Proveedor\Mail\DocumentacionIncompletaMail;
use App\Modules\Documentos_Proveedor\Models\Archivo;
use App\Modules\Documentos_Proveedor\Models\DocumentoProveedor;
use App\Modules\Documentos_Proveedor\Models\TipoDocumento;
use App\Modules\Documentos_Proveedor\Services\DocumentoProveedorService;
use App\Modules\Documentos_Proveedor\Services\RecordatorioDocumentacionService;
use App\Modules\Proveedores\Models\EstadoProveedor;
use App\Modules\Proveedores\Models\Proveedor;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Recordatorio de registro incompleto (29-oct-2026, ampliado el 22-dic-2026):
 * desde que el proveedor se registra, cada 3 días un correo con lo que le
 * falta, la ficha y/o los documentos obligatorios, hasta que no le falte nada.
 *
 * La base de pruebas tiene proveedores reales, así que cada prueba mira solo
 * si SU proveedor está o no en la lista.
 */
class RecordatorioDocumentacionTest extends TestCase
{
    private function servicio(): RecordatorioDocumentacionService
    {
        return app(RecordatorioDocumentacionService::class);
    }

    /** Proveedor registrado hace $dias días, con la ficha en el porcentaje dado. */
    private function proveedor(int $dias = 3, int $porcentajeFicha = 0, array $extra = []): Proveedor
    {
        [, $proveedor] = $this->crearProveedorConUsuario($this->crearEmpresa(), [
            'Ciudad' => 'Quito',
            'Fecha_Creacion' => now()->subDays($dias),
            'Porcentaje_Completado_Ficha' => $porcentajeFicha,
            ...$extra,
        ]);

        // Al internacional no se le exige ningún documento: la condición solo
        // vale para el nacional.
        if (! $proveedor->Es_Internacional) {
            $this->assertGreaterThan(
                1,
                $this->obligatorios($proveedor)->count(),
                'Hacen falta al menos 2 obligatorios para que subir uno deje la documentación incompleta.'
            );
        }

        return $proveedor;
    }

    private function obligatorios(Proveedor $proveedor)
    {
        return app(DocumentoProveedorService::class)->tiposObligatoriosAplicables($proveedor);
    }

    private function subir(Proveedor $proveedor, TipoDocumento $tipo): void
    {
        $archivo = Archivo::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Nombre_Original' => 'doc.pdf',
            'Ruta_Almacenamiento' => 'pruebas/'.uniqid().'.pdf',
            'Hash_Archivo' => hash('sha256', uniqid('', true)),
            'Tipo_Mime' => 'application/pdf',
            'Tamano_Bytes' => 1024,
            'Categoria_Archivo' => 'test',
            'Id_Usuario_Carga' => $proveedor->usuarios()->value('Usuario.Id_Usuario'),
            'Fecha_Carga' => now(),
            'Activo' => 1,
        ]);

        DocumentoProveedor::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Id_Tipo_Documento' => $tipo->Id_Tipo_Documento,
            'Id_Archivo' => $archivo->Id_Archivo,
            'Estado' => 'Vigente',
            'Estado_Calificacion' => 'Pendiente',
            'Activo' => 1,
            'Fecha_Creacion' => now(),
        ]);
    }

    private function filaDe(Proveedor $proveedor): ?array
    {
        // Solo SU proveedor: recorrer todos los de la base tarda minutos
        // desde una máquina lejos del servidor de base de datos.
        return $this->servicio()->proveedoresParaRecordar(null, [(int) $proveedor->Id_Proveedor])
            ->first(fn (array $fila) => (int) $fila['proveedor']->Id_Proveedor === (int) $proveedor->Id_Proveedor);
    }

    public function test_a_los_tres_dias_del_registro_le_recuerda_la_ficha_y_todos_los_documentos(): void
    {
        $proveedor = $this->proveedor(dias: 3, porcentajeFicha: 33);

        $fila = $this->filaDe($proveedor);

        $this->assertNotNull($fila, 'Registrado hace 3 días sin nada: tiene que estar en la lista.');
        $this->assertTrue($fila['ficha_pendiente']);
        $this->assertSame(33, $fila['porcentaje_ficha']);
        $this->assertCount($this->obligatorios($proveedor)->count(), $fila['faltantes']);
    }

    public function test_antes_de_los_tres_dias_no(): void
    {
        $proveedor = $this->proveedor(dias: 2);

        $this->assertNull($this->filaDe($proveedor));
    }

    public function test_con_la_ficha_completa_solo_le_pide_los_documentos_que_faltan(): void
    {
        $proveedor = $this->proveedor(dias: 5, porcentajeFicha: 100);
        $this->subir($proveedor, $this->obligatorios($proveedor)->first());

        $fila = $this->filaDe($proveedor);

        $this->assertNotNull($fila);
        $this->assertFalse($fila['ficha_pendiente']);
        $this->assertCount($this->obligatorios($proveedor)->count() - 1, $fila['faltantes']);
    }

    public function test_con_todos_los_documentos_pero_la_ficha_sin_terminar_le_pide_solo_la_ficha(): void
    {
        $proveedor = $this->proveedor(dias: 4, porcentajeFicha: 66);
        $this->obligatorios($proveedor)->each(fn (TipoDocumento $tipo) => $this->subir($proveedor, $tipo));

        $fila = $this->filaDe($proveedor);

        $this->assertNotNull($fila);
        $this->assertTrue($fila['ficha_pendiente']);
        $this->assertSame([], $fila['faltantes']);
    }

    public function test_si_no_le_falta_nada_no_le_llega(): void
    {
        $proveedor = $this->proveedor(dias: 10, porcentajeFicha: 100);
        $this->obligatorios($proveedor)->each(fn (TipoDocumento $tipo) => $this->subir($proveedor, $tipo));

        $this->assertNull($this->filaDe($proveedor));
    }

    public function test_rechazado_o_con_el_usuario_inactivo_no_le_llega(): void
    {
        $rechazado = $this->proveedor(dias: 5, extra: ['Id_Estado_Proveedor' => EstadoProveedor::RECHAZADO]);
        $this->assertNull($this->filaDe($rechazado));

        $sinUsuario = $this->proveedor(dias: 5);
        $sinUsuario->usuarios()->first()->forceFill(['Activo' => false])->save();
        $this->assertNull($this->filaDe($sinUsuario));
    }

    public function test_al_internacional_con_la_ficha_completa_no_le_pide_documentos(): void
    {
        $proveedor = $this->proveedor(dias: 5, porcentajeFicha: 100, extra: ['Es_Internacional' => true]);

        $this->assertCount(0, $this->obligatorios($proveedor));
        $this->assertNull($this->filaDe($proveedor));
    }

    public function test_al_internacional_con_la_ficha_sin_terminar_solo_le_pide_la_ficha(): void
    {
        $proveedor = $this->proveedor(dias: 5, porcentajeFicha: 33, extra: ['Es_Internacional' => true]);

        $fila = $this->filaDe($proveedor);

        $this->assertNotNull($fila);
        $this->assertTrue($fila['ficha_pendiente']);
        $this->assertSame([], $fila['faltantes']);
    }

    public function test_el_comando_manda_el_correo_y_repite_a_los_tres_dias(): void
    {
        Mail::fake();
        $proveedor = $this->proveedor(dias: 3, porcentajeFicha: 0);

        $this->artisan('documentos:recordar-incompletos', ['--proveedor' => [$proveedor->Id_Proveedor]])->assertSuccessful();

        Mail::assertQueued(DocumentacionIncompletaMail::class, fn ($mail) => $mail->hasTo($proveedor->Email)
            && $mail->fichaPendiente
            && count($mail->faltantes) > 0
            && str_contains($mail->envelope()->subject, 'le falta la ficha y'));
        $this->assertNotNull($proveedor->fresh()->Fecha_Aviso_Documentacion_Incompleta);

        // Mismo día y dos días después: no.
        $this->assertNull($this->filaDe($proveedor));
        $proveedor->forceFill(['Fecha_Aviso_Documentacion_Incompleta' => now()->subDays(2)])->save();
        $this->assertNull($this->filaDe($proveedor));

        // Tres días después del aviso: otra vez, y si ya terminó la ficha,
        // solo le pide los documentos.
        $proveedor->forceFill([
            'Fecha_Aviso_Documentacion_Incompleta' => now()->subDays(3),
            'Porcentaje_Completado_Ficha' => 100,
        ])->save();
        $fila = $this->filaDe($proveedor);
        $this->assertNotNull($fila);
        $this->assertFalse($fila['ficha_pendiente']);
        $this->assertNotEmpty($fila['faltantes']);
    }

    public function test_el_correo_dice_lo_que_falta(): void
    {
        $ambos = new DocumentacionIncompletaMail(
            'PROVEEDOR DE PRUEBA', 'Hanaska', true, 33, ['RUC', 'Permiso de funcionamiento'], 3,
            'https://portal.test/mi-ficha', 'https://portal.test/documentos',
        );
        $this->assertSame('Registro incompleto: le falta la ficha y 2 documentos', $ambos->envelope()->subject);
        $ambos->assertSeeInHtml('Completar y enviar su ficha (lleva 33%)');
        $ambos->assertSeeInHtml('Permiso de funcionamiento');
        $ambos->assertSeeInHtml('https://portal.test/mi-ficha');
        $ambos->assertSeeInHtml('cada 3 días');

        $soloDocumentos = new DocumentacionIncompletaMail(
            'PROVEEDOR DE PRUEBA', 'Hanaska', false, 100, ['RUC'], 3,
            'https://portal.test/mi-ficha', 'https://portal.test/documentos',
        );
        $this->assertSame('Documentación incompleta: le falta 1 documento', $soloDocumentos->envelope()->subject);
        $soloDocumentos->assertDontSeeInHtml('Completar y enviar su ficha');
        $soloDocumentos->assertSeeInHtml('Cargar mis documentos');

        $soloFicha = new DocumentacionIncompletaMail(
            'PROVEEDOR DE PRUEBA', 'Hanaska', true, 66, [], 3,
            'https://portal.test/mi-ficha', 'https://portal.test/documentos',
        );
        $this->assertSame('Registro incompleto: le falta completar la ficha', $soloFicha->envelope()->subject);
        $soloFicha->assertDontSeeInHtml('Documentos obligatorios que faltan');
    }

    public function test_simular_no_manda_ni_marca(): void
    {
        Mail::fake();
        $proveedor = $this->proveedor(dias: 6);

        $this->artisan('documentos:recordar-incompletos', ['--simular' => true, '--proveedor' => [$proveedor->Id_Proveedor]])->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertNull($proveedor->fresh()->Fecha_Aviso_Documentacion_Incompleta);
    }
}
