<?php

namespace Tests\Feature\Documentos;

use App\Modules\Documentos_Proveedor\Mail\DocumentoRechazadoMail;
use App\Modules\Documentos_Proveedor\Models\Archivo;
use App\Modules\Documentos_Proveedor\Models\DocumentoProveedor;
use App\Modules\Documentos_Proveedor\Models\TipoDocumento;
use App\Modules\Documentos_Proveedor\Notifications\DocumentoRechazadoNotification;
use App\Modules\Proveedores\Models\Proveedor;
use App\Modules\Proveedores\Services\CalificacionProveedorService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Aviso al proveedor cuando Calidad le rechaza un documento (14-dic-2026).
 * Antes no existía: el proveedor TORRES AYALA tuvo dos documentos
 * rechazados el 08-dic y nunca recibió un correo.
 */
class AvisoDocumentoRechazadoTest extends TestCase
{
    private function documentoDe(Proveedor $proveedor, int $idUsuarioCarga): DocumentoProveedor
    {
        // Un tipo que no sea informativo y no pida fecha de caducidad.
        $tipo = TipoDocumento::where('Activo', 1)
            ->where('Requiere_Fecha_Caducidad', 0)
            ->get()
            ->first(fn (TipoDocumento $t) => ! $t->esInformativo());

        $archivo = Archivo::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Nombre_Original' => 'test.pdf',
            'Ruta_Almacenamiento' => 'tests/test.pdf',
            'Hash_Archivo' => hash('sha256', 'test'),
            'Tipo_Mime' => 'application/pdf',
            'Tamano_Bytes' => 1024,
            'Categoria_Archivo' => 'test',
            'Id_Usuario_Carga' => $idUsuarioCarga,
            'Fecha_Carga' => now(),
            'Activo' => 1,
        ]);

        return DocumentoProveedor::create([
            'Id_Proveedor' => $proveedor->Id_Proveedor,
            'Id_Tipo_Documento' => $tipo->Id_Tipo_Documento,
            'Id_Archivo' => $archivo->Id_Archivo,
            'Estado' => 'Vigente',
            'Activo' => 1,
            'Fecha_Creacion' => now(),
        ]);
    }

    public function test_rechazar_un_documento_avisa_al_proveedor_con_el_motivo(): void
    {
        Notification::fake();

        $empresa = $this->crearEmpresa();
        $calidad = $this->crearUsuarioInterno($empresa, 'Admin');
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $documento = $this->documentoDe($proveedor, $calidad->Id_Usuario);

        app(CalificacionProveedorService::class)->calificarDocumento(
            $calidad, $empresa->Id_Empresa, $documento->Id_Documento_Proveedor,
            aprobado: false, observacion: 'Falta la firma del representante.'
        );

        Notification::assertSentOnDemand(
            DocumentoRechazadoNotification::class,
            function (DocumentoRechazadoNotification $n, array $canales, AnonymousNotifiable $destino) use ($proveedor, $documento) {
                return $destino->routes['mail'] === $proveedor->Email
                    && $n->emailDestino === $proveedor->Email
                    && $n->motivo === 'Falta la firma del representante.'
                    && $n->nombreDocumento === $documento->tipoDocumento->Nombre_Documento;
            }
        );
    }

    public function test_aprobar_un_documento_no_manda_el_aviso_de_rechazo(): void
    {
        Notification::fake();

        $empresa = $this->crearEmpresa();
        $calidad = $this->crearUsuarioInterno($empresa, 'Admin');
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $documento = $this->documentoDe($proveedor, $calidad->Id_Usuario);

        app(CalificacionProveedorService::class)->calificarDocumento(
            $calidad, $empresa->Id_Empresa, $documento->Id_Documento_Proveedor,
            aprobado: true, observacion: null
        );

        Notification::assertSentOnDemandTimes(DocumentoRechazadoNotification::class, 0);
    }

    public function test_guardar_el_mismo_rechazo_dos_veces_avisa_una_sola_vez(): void
    {
        Notification::fake();

        $empresa = $this->crearEmpresa();
        $calidad = $this->crearUsuarioInterno($empresa, 'Admin');
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $documento = $this->documentoDe($proveedor, $calidad->Id_Usuario);
        $servicio = app(CalificacionProveedorService::class);

        $servicio->calificarDocumento($calidad, $empresa->Id_Empresa, $documento->Id_Documento_Proveedor, false, 'Ilegible.');
        $servicio->calificarDocumento($calidad, $empresa->Id_Empresa, $documento->Id_Documento_Proveedor, false, 'Ilegible.');
        Notification::assertSentOnDemandTimes(DocumentoRechazadoNotification::class, 1);

        // Si Calidad cambia el motivo, el proveedor sí debe enterarse.
        $servicio->calificarDocumento($calidad, $empresa->Id_Empresa, $documento->Id_Documento_Proveedor, false, 'Ilegible y sin sello.');
        Notification::assertSentOnDemandTimes(DocumentoRechazadoNotification::class, 2);
    }

    public function test_sin_correo_en_la_ficha_no_falla_ni_avisa(): void
    {
        Notification::fake();

        $empresa = $this->crearEmpresa();
        $calidad = $this->crearUsuarioInterno($empresa, 'Admin');
        [, $proveedor] = $this->crearProveedorConUsuario($empresa);
        $proveedor->forceFill(['Email' => null])->save();
        $documento = $this->documentoDe($proveedor, $calidad->Id_Usuario);

        $resultado = app(CalificacionProveedorService::class)->calificarDocumento(
            $calidad, $empresa->Id_Empresa, $documento->Id_Documento_Proveedor,
            aprobado: false, observacion: 'Vencido.'
        );

        $this->assertSame('Rechazado', $resultado->Estado_Calificacion);
        Notification::assertSentOnDemandTimes(DocumentoRechazadoNotification::class, 0);
    }

    public function test_el_correo_lleva_documento_motivo_y_enlace(): void
    {
        $html = (new DocumentoRechazadoMail(
            'Carta de Garantia',
            'El documento adjunto no corresponde a carta de garantía',
            'PROVEEDOR DE PRUEBA',
            'Hanaska',
            'https://portal.example/documentos',
        ))->render();

        $this->assertStringContainsString('Carta de Garantia', $html);
        $this->assertStringContainsString('no corresponde a carta de garant', $html);
        $this->assertStringContainsString('https://portal.example/documentos', $html);
        $this->assertStringContainsString('Registrar documentación actualizada', $html);
    }
}
