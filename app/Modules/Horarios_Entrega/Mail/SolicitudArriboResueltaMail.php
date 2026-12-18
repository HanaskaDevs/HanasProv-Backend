<?php

namespace App\Modules\Horarios_Entrega\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * "Ya está aprobada, no tienes que hacer nada" (18-dic-2026, pedido del
 * usuario): una solicitud de arribo les llegó a varios aprobadores de
 * Bodega (camión con turnos de varias clasificaciones, o un titular y su
 * delegado) y uno ya la resolvió. Les llega a los demás. Encolado, como
 * SolicitudAprobacionArriboMail.
 */
class SolicitudArriboResueltaMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $nombreProveedor,
        public string $horaProgramada,
        public string $clasificaciones,
        public bool $aprobada,
        public string $resueltoPor,
        public string $horaResolucion,
        public ?string $motivo = null,
    ) {
    }

    public function envelope(): Envelope
    {
        $estado = $this->aprobada ? 'ya aprobada' : 'ya rechazada';

        return new Envelope(
            subject: "Solicitud de arribo {$estado}: {$this->nombreProveedor}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.solicitud-arribo-resuelta',
            with: [
                'nombreProveedor' => $this->nombreProveedor,
                'horaProgramada' => $this->horaProgramada,
                'clasificaciones' => $this->clasificaciones,
                'aprobada' => $this->aprobada,
                'resueltoPor' => $this->resueltoPor,
                'horaResolucion' => $this->horaResolucion,
                'motivo' => $this->motivo,
            ],
        );
    }
}
