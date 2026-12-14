<?php

namespace App\Modules\Documentos_Proveedor\Notifications;

use App\Modules\Documentos_Proveedor\Mail\DocumentoRechazadoMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Se manda por ruta anónima a la casilla de la ficha del proveedor
 * (Proveedor no es un Notifiable), igual que los avisos de vencimiento y
 * los de aprobado/rechazado. Encolado: sale por el worker de la cola.
 */
class DocumentoRechazadoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $emailDestino,
        public string $nombreDocumento,
        public ?string $motivo,
        public string $nombreProveedor,
        public string $nombreEmpresa,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): DocumentoRechazadoMail
    {
        $urlDocumentos = rtrim(config('app.frontend_url'), '/').'/documentos';

        return (new DocumentoRechazadoMail(
            $this->nombreDocumento,
            $this->motivo,
            $this->nombreProveedor,
            $this->nombreEmpresa,
            $urlDocumentos,
        ))->to($this->emailDestino);
    }
}
