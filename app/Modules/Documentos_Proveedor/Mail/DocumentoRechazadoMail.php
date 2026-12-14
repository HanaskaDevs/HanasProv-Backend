<?php

namespace App\Modules\Documentos_Proveedor\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Aviso al proveedor de que Calidad rechazó uno de sus documentos, con el
 * motivo y el enlace para volver a cargarlo.
 *
 * Existe desde el 14-dic-2026: antes el único correo de rechazo salía al
 * cerrar la calificación de productos (el último paso de la revisión), que
 * en la práctica casi nunca se registra, así que los proveedores no se
 * enteraban de que tenían documentos por corregir (caso TORRES AYALA).
 *
 * Encolado (ShouldQueue): el envío SMTP no ocurre dentro de la petición,
 * igual que los demás correos del portal.
 */
class DocumentoRechazadoMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $nombreDocumento,
        public ?string $motivo,
        public string $nombreProveedor,
        public string $nombreEmpresa,
        public string $urlDocumentos,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Documento rechazado: '.$this->nombreDocumento.' - debe corregirlo en el portal',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.documento-rechazado',
            with: [
                'nombreDocumento' => $this->nombreDocumento,
                'motivo' => $this->motivo,
                'nombreProveedor' => $this->nombreProveedor,
                'nombreEmpresa' => $this->nombreEmpresa,
                'urlDocumentos' => $this->urlDocumentos,
            ],
        );
    }
}
