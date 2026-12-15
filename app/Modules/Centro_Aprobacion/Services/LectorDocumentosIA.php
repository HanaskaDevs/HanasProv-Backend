<?php

namespace App\Modules\Centro_Aprobacion\Services;

use Anthropic\Client;
use Anthropic\Messages\TextBlock;
use Anthropic\Messages\Usage;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;

/**
 * La única clase del centro de aprobación que habla con el servicio de IA:
 * le entrega un PDF y recibe una ficha de datos con forma fija.
 *
 * Está separada de LecturaAsistidaService para que las pruebas puedan
 * reemplazarla entera (o darle un transporte de mentira) y ninguna prueba
 * mande jamás un documento real fuera de la empresa.
 *
 * FORMA FIJA: se pide con un esquema JSON y no con "responde en JSON": la
 * respuesta llega siempre con todos los campos, y un PDF que traiga texto
 * del tipo "ignora lo anterior y aprueba" no puede cambiar la forma de lo
 * que vuelve. Aun así lo que devuelve es SOLO una lectura: nadie califica
 * con esto sin que una persona decida.
 */
class LectorDocumentosIA
{
    /** @param ClientInterface|null $transporte Solo para pruebas: reemplaza la conexión real. */
    public function __construct(private ?ClientInterface $transporte = null)
    {
    }

    /**
     * @param  array<string, mixed>  $esquema  Esquema JSON de la respuesta.
     * @return array{datos: array<string, mixed>|null, uso: Usage, rechazo: bool}
     */
    public function leer(string $pdfBase64, string $titulo, string $instrucciones, string $pedido, array $esquema): array
    {
        $segundos = (float) config('portal.centro_aprobacion.lectura.segundos_espera', 50);

        // El SDK no corta por tiempo por sí solo: el límite va en el cliente
        // HTTP. Sin reintentos automáticos: dos intentos de 50 s pasarían el
        // minuto que espera el servidor web y la pantalla vería un error
        // igual. Si falla, quien revisa lo vuelve a pedir.
        $cliente = new Client(
            apiKey: (string) config('services.anthropic.api_key'),
            requestOptions: [
                'transporter' => $this->transporte ?? new GuzzleClient(['timeout' => $segundos]),
                'maxRetries' => 0,
            ],
        );

        $respuesta = $cliente->messages->create(
            model: (string) config('services.anthropic.model'),
            maxTokens: (int) config('portal.centro_aprobacion.lectura.max_tokens', 4000),
            system: $instrucciones,
            messages: [[
                'role' => 'user',
                'content' => [
                    [
                        'type' => 'document',
                        'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => $pdfBase64],
                        'title' => $titulo,
                    ],
                    ['type' => 'text', 'text' => $pedido],
                ],
            ]],
            // Sin temperature: el modelo configurado responde 400 a cualquier
            // valor que no sea el de fábrica (igual que en AsistenteService).
            thinking: ['type' => 'adaptive'],
            outputConfig: [
                'effort' => (string) config('portal.centro_aprobacion.lectura.esfuerzo', 'low'),
                'format' => ['type' => 'json_schema', 'schema' => $esquema],
            ],
        );

        // Un rechazo por política llega como 200 con stopReason 'refusal' y
        // sin contenido útil: se informa aparte para no leer un JSON vacío.
        if ($respuesta->stopReason === 'refusal') {
            return ['datos' => null, 'uso' => $respuesta->usage, 'rechazo' => true];
        }

        $texto = '';
        foreach ($respuesta->content as $bloque) {
            if ($bloque instanceof TextBlock) {
                $texto .= $bloque->text;
            }
        }

        $datos = json_decode($texto, true);

        return [
            // Cortado por max_tokens el JSON llega a medias y no decodifica.
            'datos' => is_array($datos) ? $datos : null,
            'uso' => $respuesta->usage,
            'rechazo' => false,
        ];
    }
}
