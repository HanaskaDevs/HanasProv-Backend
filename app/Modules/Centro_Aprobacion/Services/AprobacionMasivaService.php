<?php

namespace App\Modules\Centro_Aprobacion\Services;

use App\Modules\Auth\Models\Usuario;
use App\Modules\Documentos_Proveedor\Models\DocumentoProveedor;
use App\Modules\Ficha_Productos\Models\Producto;
use App\Modules\Proveedores\Models\EstadoProveedor;
use App\Modules\Proveedores\Models\Proveedor;
use App\Modules\Proveedores\Services\CalificacionProveedorService;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Aprobar varios documentos o productos de una vez, desde el centro de
 * aprobación (15-dic-2026).
 *
 * NO TIENE REGLAS PROPIAS. Cada aprobación pasa por
 * CalificacionProveedorService, uno por uno, exactamente como si se hubiera
 * apretado el visto en la pantalla de siempre: mismos permisos, mismos
 * frenos (fecha de caducidad faltante, documento vencido, producto que
 * todavía no pasó la primera revisión), mismo paso automático a Aprobado
 * con su correo. Lo único que agrega es el lote y el reporte.
 *
 * NO ES TODO O NADA, a diferencia de la aprobación múltiple de Compras
 * (RevisionComprasProductoService::aprobarVarios). Acá cada documento tiene
 * sus propios frenos: si de 30 seleccionados a 2 les falta la fecha de
 * caducidad, se aprueban los 28 y se dice cuáles 2 no y por qué. Perder el
 * trabajo de 28 por 2 es justo lo que esta pantalla quiere evitar.
 *
 * RECHAZAR NO VA POR LOTE, a propósito: un rechazo necesita su motivo, y el
 * motivo es de cada documento.
 */
class AprobacionMasivaService
{
    public function __construct(
        private CalificacionProveedorService $calificacion,
        private CentroAprobacionService $centro,
    ) {
    }

    /**
     * @param  array<int, int>  $ids
     * @return array{aprobados: int, no_aprobados: int, resultados: list<array{id: int, aprobado: bool, motivo: string|null}>, proveedores_aprobados: list<array{id_proveedor: int, proveedor: string}>}
     */
    public function aprobarDocumentos(Usuario $usuario, int $idEmpresaActiva, array $ids): array
    {
        $this->verificarPuedeAprobar($usuario, $idEmpresaActiva, 'documentos');

        $ids = $this->normalizar($ids);

        $documentos = DocumentoProveedor::whereHas('proveedor', fn ($q) => $q->where('Id_Empresa', $idEmpresaActiva)->where('Activo', 1))
            ->where('Activo', 1)
            ->whereIntegerInRaw('Id_Documento_Proveedor', $ids)
            ->get(['Id_Documento_Proveedor', 'Id_Proveedor', 'Estado_Calificacion'])
            ->keyBy('Id_Documento_Proveedor');

        $idsProveedor = $documentos->pluck('Id_Proveedor')->unique()->values()->all();
        $aprobadosAntes = $this->proveedoresAprobados($idsProveedor);

        $resultados = [];

        foreach ($ids as $id) {
            $documento = $documentos->get($id);

            if (! $documento) {
                $resultados[] = $this->fallo($id, 'Ya no está disponible.');

                continue;
            }

            // Lo que alguien más calificó mientras tanto no se pisa: quien
            // seleccionó lo vio "sin calificar".
            if ($documento->Estado_Calificacion !== null) {
                $resultados[] = $this->fallo($id, 'Otra persona ya lo calificó.');

                continue;
            }

            $resultados[] = $this->intentar(
                $id,
                fn () => $this->calificacion->calificarDocumento($usuario, $idEmpresaActiva, $id, true, null),
                fn () => DocumentoProveedor::whereKey($id)->value('Estado_Calificacion') === 'Aprobado'
            );
        }

        return $this->reporte($resultados, $idsProveedor, $aprobadosAntes);
    }

    /**
     * Segunda revisión (Calidad) de varios productos. Los que todavía están
     * en la primera revisión no se aprueban desde acá.
     *
     * @param  array<int, int>  $ids
     * @return array{aprobados: int, no_aprobados: int, resultados: list<array{id: int, aprobado: bool, motivo: string|null}>, proveedores_aprobados: list<array{id_proveedor: int, proveedor: string}>}
     */
    public function aprobarProductos(Usuario $usuario, int $idEmpresaActiva, array $ids): array
    {
        $this->verificarPuedeAprobar($usuario, $idEmpresaActiva, 'productos');

        $ids = $this->normalizar($ids);

        $productos = Producto::whereHas('proveedor', fn ($q) => $q->where('Id_Empresa', $idEmpresaActiva)->where('Activo', 1))
            ->where('Activo', 1)
            ->whereIntegerInRaw('Id_Producto', $ids)
            ->get(['Id_Producto', 'Id_Proveedor', 'Estado_Calificacion', 'Etapa_Aprobacion'])
            ->keyBy('Id_Producto');

        $idsProveedor = $productos->pluck('Id_Proveedor')->unique()->values()->all();
        $aprobadosAntes = $this->proveedoresAprobados($idsProveedor);

        $resultados = [];

        foreach ($ids as $id) {
            $producto = $productos->get($id);

            if (! $producto) {
                $resultados[] = $this->fallo($id, 'Ya no está disponible.');

                continue;
            }

            if ($producto->Estado_Calificacion !== 'Pendiente') {
                $resultados[] = $this->fallo($id, 'Otra persona ya lo calificó.');

                continue;
            }

            $resultados[] = $this->intentar(
                $id,
                fn () => $this->calificacion->calificarProducto($usuario, $idEmpresaActiva, $id, true, null),
                fn () => Producto::whereKey($id)->value('Estado_Calificacion') === 'Aprobado'
            );
        }

        return $this->reporte($resultados, $idsProveedor, $aprobadosAntes);
    }

    /**
     * El permiso se comprueba ANTES de mirar ningún id. Cada aprobación lo
     * vuelve a comprobar en CalificacionProveedorService, pero sin esto un
     * lote cuyos ids no existen terminaba en 200 "0 aprobados" para alguien
     * que no debería poder ni preguntar.
     */
    private function verificarPuedeAprobar(Usuario $usuario, int $idEmpresaActiva, string $que): void
    {
        if (! $this->centro->permisos($usuario, $idEmpresaActiva)[$que]) {
            throw new AccessDeniedHttpException('Solo Calidad, Admin y Sistemas pueden aprobar '.$que.'.');
        }
    }

    /**
     * Corre una aprobación y traduce lo que pase a una fila del reporte.
     *
     * El 403 se deja pasar: no es un problema de ESE elemento, es que el
     * usuario no puede calificar, y vale para todo el lote.
     *
     * Un error inesperado no corta el lote. Puede ocurrir DESPUÉS de que la
     * aprobación quedó guardada (por ejemplo, al encolar el correo de
     * "proveedor aprobado"), así que se vuelve a mirar la base antes de
     * decir que falló: decir "no se aprobó" de algo que sí se aprobó es
     * peor que el error.
     *
     * @return array{id: int, aprobado: bool, motivo: string|null}
     */
    private function intentar(int $id, callable $aprobar, callable $quedoAprobado): array
    {
        try {
            $aprobar();

            return ['id' => $id, 'aprobado' => true, 'motivo' => null];
        } catch (AccessDeniedHttpException $e) {
            throw $e;
        } catch (ValidationException $e) {
            return $this->fallo($id, (string) (collect($e->errors())->flatten()->first() ?? 'No se pudo aprobar.'));
        } catch (\Throwable $e) {
            Log::error('Centro de aprobación: error al aprobar en lote', ['id' => $id, 'error' => $e->getMessage()]);

            if ($quedoAprobado()) {
                return ['id' => $id, 'aprobado' => true, 'motivo' => null];
            }

            return $this->fallo($id, 'No se pudo aprobar por un error inesperado. Inténtalo de nuevo.');
        }
    }

    /** @return array{id: int, aprobado: bool, motivo: string} */
    private function fallo(int $id, string $motivo): array
    {
        return ['id' => $id, 'aprobado' => false, 'motivo' => $motivo];
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private function normalizar(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id) => $id > 0)));
        $maximo = (int) config('portal.centro_aprobacion.max_por_lote', 100);

        if ($ids === []) {
            throw ValidationException::withMessages(['ids' => ['Selecciona al menos un elemento.']]);
        }

        if (count($ids) > $maximo) {
            throw ValidationException::withMessages(['ids' => ["Aprueba como máximo {$maximo} por vez."]]);
        }

        return $ids;
    }

    /**
     * @param  array<int, int>  $idsProveedor
     * @return array<int, string> id => nombre, solo de los que están Aprobados
     */
    private function proveedoresAprobados(array $idsProveedor): array
    {
        if ($idsProveedor === []) {
            return [];
        }

        return Proveedor::whereIntegerInRaw('Id_Proveedor', $idsProveedor)
            ->where('Id_Estado_Proveedor', EstadoProveedor::APROBADO)
            ->get(['Id_Proveedor', 'Razon_Social', 'Nombre_Comercial'])
            ->mapWithKeys(fn (Proveedor $p) => [(int) $p->Id_Proveedor => $p->nombreVisible()])
            ->all();
    }

    /**
     * Arma la respuesta. "proveedores_aprobados" son los que pasaron a
     * Aprobado POR este lote: es lo que la pantalla celebra.
     */
    private function reporte(array $resultados, array $idsProveedor, array $aprobadosAntes): array
    {
        $nuevos = array_diff_key($this->proveedoresAprobados($idsProveedor), $aprobadosAntes);
        $aprobados = count(array_filter($resultados, fn (array $r) => $r['aprobado']));

        return [
            'aprobados' => $aprobados,
            'no_aprobados' => count($resultados) - $aprobados,
            'resultados' => $resultados,
            'proveedores_aprobados' => collect($nuevos)
                ->map(fn (string $nombre, int $id) => ['id_proveedor' => $id, 'proveedor' => $nombre])
                ->values()
                ->all(),
        ];
    }
}
