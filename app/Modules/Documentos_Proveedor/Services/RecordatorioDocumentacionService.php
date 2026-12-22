<?php

namespace App\Modules\Documentos_Proveedor\Services;

use App\Modules\Proveedores\Models\EstadoProveedor;
use App\Modules\Proveedores\Models\Proveedor;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Recordatorio de registro incompleto: ficha y documentos obligatorios.
 *
 * Historia:
 *  - 29-oct-2026: nació solo para documentos. Avisaba al que ya había subido
 *    al menos uno y llevaba 7 días sin subir otro.
 *  - 22-dic-2026 (pedido del usuario): desde que el proveedor se registra le
 *    llega un correo cada 3 días (config portal.dias_recordatorio_
 *    documentacion) con TODO lo que le falta: la ficha, si no la terminó, y
 *    los documentos obligatorios que no subió. El contenido se calcula en
 *    cada envío: si termina la ficha, el siguiente correo ya solo le pide
 *    los documentos. Cuando no le falta nada, deja de llegar.
 *    Ya no importa si subió algún documento ni cuándo fue la última subida:
 *    el que nunca empezó es justamente al que más hay que recordarle.
 *
 * A QUIÉN:
 *  - Proveedores activos que NO estén rechazados.
 *  - Con un usuario activo vinculado: es quien puede entrar a completarlo.
 *  - Con la ficha sin terminar (Porcentaje_Completado_Ficha < 100) o con
 *    obligatorios sin subir (mismo criterio de "faltante" que
 *    DocumentoProveedorService::pendientesDeDocumentacion; al proveedor
 *    internacional no se le exige ninguno).
 *
 * CUÁNDO:
 *  - El primero, a los 3 días del registro (Proveedor.Fecha_Creacion: el
 *    "cascarón" de Proveedor se crea al activar la cuenta).
 *  - Después, cada 3 días desde el último aviso
 *    (Proveedor.Fecha_Aviso_Documentacion_Incompleta).
 *  Se cuentan días de calendario: el comando corre una vez al día (09:00),
 *  así que la hora del registro no corre el aviso al día siguiente.
 */
class RecordatorioDocumentacionService
{
    public function __construct(protected DocumentoProveedorService $documentoService)
    {
    }

    public function diasEntreAvisos(): int
    {
        return max(1, (int) config('portal.dias_recordatorio_documentacion', 3));
    }

    /**
     * Proveedores a los que hoy corresponde recordarles, cada uno con lo que
     * le falta. $soloProveedores limita la búsqueda a esos Id_Proveedor
     * (opción --proveedor del comando y pruebas); null = todos.
     *
     * @param  list<int>|null  $soloProveedores
     * @return Collection<int, array{proveedor: Proveedor, ficha_pendiente: bool, porcentaje_ficha: int, faltantes: list<string>, registrado: Carbon}>
     */
    public function proveedoresParaRecordar(?Carbon $hoy = null, ?array $soloProveedores = null): Collection
    {
        $hoy = ($hoy ?? now())->copy()->startOfDay();

        // "Hace N días o más" en días de calendario: todo lo anterior al
        // comienzo del día siguiente a (hoy - N).
        $corte = $hoy->copy()->subDays($this->diasEntreAvisos())->addDay();

        return Proveedor::query()
            ->when($soloProveedores !== null, fn ($query) => $query->whereIn('Id_Proveedor', $soloProveedores))
            ->where('Activo', 1)
            ->where('Id_Estado_Proveedor', '!=', EstadoProveedor::RECHAZADO)
            ->whereNotNull('Email')
            ->where('Email', '!=', '')
            ->whereNotNull('Fecha_Creacion')
            ->where('Fecha_Creacion', '<', $corte)
            ->where(fn ($query) => $query
                ->whereNull('Fecha_Aviso_Documentacion_Incompleta')
                ->orWhere('Fecha_Aviso_Documentacion_Incompleta', '<', $corte))
            ->whereHas('usuarios', fn ($query) => $query
                ->where('Usuario.Activo', 1)
                ->where('Usuario_Proveedor.Activo', 1))
            ->with('empresa')
            ->orderBy('Id_Proveedor')
            ->get()
            ->map(function (Proveedor $proveedor) {
                $porcentaje = (int) $proveedor->Porcentaje_Completado_Ficha;
                $fichaPendiente = $porcentaje < 100;
                $faltantes = $this->documentoService->pendientesDeDocumentacion($proveedor)['faltantes'];

                if (! $fichaPendiente && $faltantes === []) {
                    return null;
                }

                return [
                    'proveedor' => $proveedor,
                    'ficha_pendiente' => $fichaPendiente,
                    'porcentaje_ficha' => max(0, min(100, $porcentaje)),
                    'faltantes' => $faltantes,
                    'registrado' => $proveedor->Fecha_Creacion,
                ];
            })
            ->filter()
            ->values();
    }

    public function marcarAvisado(Proveedor $proveedor): void
    {
        $proveedor->forceFill(['Fecha_Aviso_Documentacion_Incompleta' => now()])->save();
    }
}
