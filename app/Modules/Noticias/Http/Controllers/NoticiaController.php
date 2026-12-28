<?php

namespace App\Modules\Noticias\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Noticias\Services\NoticiaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Noticias del portal (28-dic-2026). Solo lectura; quién entra lo decide el service. */
class NoticiaController extends Controller
{
    public function __construct(protected NoticiaService $noticiaService) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(
            $this->noticiaService->listar(
                $request->user(),
                (int) $request->attributes->get('id_empresa_activa'),
            )
        );
    }
}
