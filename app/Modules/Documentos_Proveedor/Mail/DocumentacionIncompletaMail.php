<?php

namespace App\Modules\Documentos_Proveedor\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Recordatorio al proveedor de que su registro está incompleto: la ficha, si
 * no la terminó, y los documentos obligatorios que le faltan (29-oct-2026,
 * ampliado a la ficha y cada 3 días el 22-dic-2026; ver
 * RecordatorioDocumentacionService).
 *
 * Encolado (ShouldQueue) como todos los correos del portal: el envío SMTP
 * no ocurre dentro del comando ni de una petición.
 */
class DocumentacionIncompletaMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  list<string>  $faltantes  Nombres de los documentos obligatorios que faltan.
     */
    public function __construct(
        public string $nombreProveedor,
        public string $nombreEmpresa,
        public bool $fichaPendiente,
        public int $porcentajeFicha,
        public array $faltantes,
        public int $diasEntreAvisos,
        public string $urlFicha,
        public string $urlDocumentos,
    ) {
    }

    public function envelope(): Envelope
    {
        $documentos = count($this->faltantes);
        $textoDocumentos = $documentos === 1 ? '1 documento' : "{$documentos} documentos";

        $asunto = match (true) {
            $this->fichaPendiente && $documentos > 0 => "Registro incompleto: le falta la ficha y {$textoDocumentos}",
            $this->fichaPendiente => 'Registro incompleto: le falta completar la ficha',
            default => "Documentación incompleta: le ".($documentos === 1 ? 'falta' : 'faltan')." {$textoDocumentos}",
        };

        return new Envelope(subject: $asunto);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.documentacion-incompleta',
            with: [
                'nombreProveedor' => $this->nombreProveedor,
                'nombreEmpresa' => $this->nombreEmpresa,
                'fichaPendiente' => $this->fichaPendiente,
                'porcentajeFicha' => $this->porcentajeFicha,
                'faltantes' => $this->faltantes,
                'diasEntreAvisos' => $this->diasEntreAvisos,
                'urlFicha' => $this->urlFicha,
                'urlDocumentos' => $this->urlDocumentos,
            ],
        );
    }
}
