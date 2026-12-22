<?php

namespace App\Console\Commands;

use App\Modules\Documentos_Proveedor\Mail\DocumentacionIncompletaMail;
use App\Modules\Documentos_Proveedor\Services\RecordatorioDocumentacionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Le recuerda por correo al proveedor que su registro está incompleto: la
 * ficha, si no la terminó, y los documentos obligatorios que le faltan.
 * Desde el registro y cada 3 días (22-dic-2026; antes, desde el 29-oct, solo
 * documentos y cada 7 días). Las reglas de a quién y cuándo están en
 * RecordatorioDocumentacionService.
 *
 * Los correos salen ESCALONADOS (portal.correos.segundos_entre_envios, 5 s
 * por defecto), como las cargas masivas: el primer día pueden ser cientos y
 * el servidor de correo corta con "450 too much mail" si llegan juntos.
 *
 * --simular: solo lista a quién le saldría el correo y qué le falta; no manda
 * nada ni marca a nadie como avisado. Para probarlo contra una base con datos
 * reales sin escribirle a nadie.
 *
 * --proveedor=ID (se puede repetir): solo esos proveedores, con las mismas
 * reglas de plazo. Para simularle o mandarle el recordatorio a uno solo.
 */
class RecordarDocumentacionIncompletaCommand extends Command
{
    protected $signature = 'documentos:recordar-incompletos {--simular : Solo listar, sin enviar ni marcar} {--proveedor=* : Solo estos Id_Proveedor}';

    protected $description = 'Cada 3 días desde el registro, avisa al proveedor qué le falta: la ficha y/o documentos obligatorios.';

    public function __construct(protected RecordatorioDocumentacionService $servicio)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $simular = (bool) $this->option('simular');
        $soloProveedores = array_values(array_filter(
            array_map('intval', (array) $this->option('proveedor')),
            fn (int $id) => $id > 0,
        ));
        $pendientes = $this->servicio->proveedoresParaRecordar(null, $soloProveedores === [] ? null : $soloProveedores);

        if ($pendientes->isEmpty()) {
            $this->info('No hay proveedores a los que recordarles su registro hoy.');

            return self::SUCCESS;
        }

        $dias = $this->servicio->diasEntreAvisos();
        $frontend = rtrim(config('app.frontend_url'), '/');
        $urlFicha = $frontend.'/mi-ficha';
        $urlDocumentos = $frontend.'/documentos';
        $segundosEntreEnvios = max(0, (int) config('portal.correos.segundos_entre_envios', 5));
        $enviados = 0;
        $conFicha = 0;

        foreach ($pendientes as $fila) {
            $proveedor = $fila['proveedor'];
            $nombreProveedor = $proveedor->Razon_Social ?: ($proveedor->Nombre_Comercial ?: $proveedor->Email);
            $empresa = $proveedor->empresa;
            $nombreEmpresa = $empresa->Nombre_Comercial ?? $empresa->Razon_Social ?? 'Hanaska';
            $conFicha += $fila['ficha_pendiente'] ? 1 : 0;

            $this->line(sprintf(
                '  %s <%s> · registrado %s · ficha %s · faltan %d documento(s)%s',
                $nombreProveedor,
                $proveedor->Email,
                $fila['registrado']->format('d/m/Y'),
                $fila['ficha_pendiente'] ? "pendiente ({$fila['porcentaje_ficha']}%)" : 'completa',
                count($fila['faltantes']),
                $fila['faltantes'] === [] ? '' : ': '.implode(', ', $fila['faltantes']),
            ));

            if ($simular) {
                continue;
            }

            Mail::to($proveedor->Email)->later(
                now()->addSeconds($enviados * $segundosEntreEnvios),
                new DocumentacionIncompletaMail(
                    $nombreProveedor,
                    $nombreEmpresa,
                    $fila['ficha_pendiente'],
                    $fila['porcentaje_ficha'],
                    $fila['faltantes'],
                    $dias,
                    $urlFicha,
                    $urlDocumentos,
                ),
            );

            $this->servicio->marcarAvisado($proveedor);
            $enviados++;
        }

        $resumen = "{$pendientes->count()} proveedor(es), {$conFicha} con la ficha pendiente";

        if ($simular) {
            $this->info("SIMULACIÓN: se le habría avisado a {$resumen}. No se envió nada.");

            return self::SUCCESS;
        }

        Log::info('Recordatorios de registro incompleto encolados', [
            'proveedores' => $pendientes->count(),
            'con_ficha_pendiente' => $conFicha,
        ]);
        $this->info("Se le avisó a {$resumen}.");

        return self::SUCCESS;
    }
}
