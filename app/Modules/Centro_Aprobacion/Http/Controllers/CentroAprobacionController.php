<?php

namespace App\Modules\Centro_Aprobacion\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Centro_Aprobacion\Services\AprobacionMasivaService;
use App\Modules\Centro_Aprobacion\Services\CentroAprobacionService;
use App\Modules\Centro_Aprobacion\Services\LecturaAsistidaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Centro de aprobación: la bandeja única de quien califica. Los permisos
 * los verifica cada service; acá solo se valida la forma de la petición.
 */
class CentroAprobacionController extends Controller
{
    public function __construct(
        protected CentroAprobacionService $centro,
        protected AprobacionMasivaService $masiva,
        protected LecturaAsistidaService $lecturas,
    ) {
    }

    public function panorama(Request $request): JsonResponse
    {
        return response()->json($this->centro->panorama($request->user(), $this->empresa($request)));
    }

    public function documentos(Request $request): JsonResponse
    {
        $datos = $request->validate(['incluir_sin_registrar' => ['nullable', 'boolean']]);

        return response()->json($this->centro->colaDocumentos(
            $request->user(),
            $this->empresa($request),
            (bool) ($datos['incluir_sin_registrar'] ?? false),
        ));
    }

    public function productos(Request $request): JsonResponse
    {
        return response()->json($this->centro->colaProductos($request->user(), $this->empresa($request)));
    }

    public function fichas(Request $request): JsonResponse
    {
        return response()->json($this->centro->colaFichas($request->user(), $this->empresa($request)));
    }

    public function aprobarDocumentos(Request $request): JsonResponse
    {
        return response()->json($this->masiva->aprobarDocumentos(
            $request->user(),
            $this->empresa($request),
            $this->ids($request),
        ));
    }

    public function aprobarProductos(Request $request): JsonResponse
    {
        return response()->json($this->masiva->aprobarProductos(
            $request->user(),
            $this->empresa($request),
            $this->ids($request),
        ));
    }

    public function leerDocumento(Request $request, int $documentoProveedor): JsonResponse
    {
        return response()->json([
            'lectura' => $this->lecturas->leer($request->user(), $this->empresa($request), $documentoProveedor),
        ]);
    }

    private function empresa(Request $request): int
    {
        return (int) $request->attributes->get('id_empresa_activa');
    }

    /** @return array<int, int> */
    private function ids(Request $request): array
    {
        $datos = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'min:1'],
        ], [
            'ids.required' => 'Selecciona al menos un elemento.',
            'ids.min' => 'Selecciona al menos un elemento.',
        ]);

        return $datos['ids'];
    }
}
