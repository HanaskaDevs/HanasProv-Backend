<?php

use App\Modules\Auth\Http\Middleware\EmpresaActiva;
use App\Modules\Noticias\Http\Controllers\NoticiaController;
use Illuminate\Support\Facades\Route;

// Noticias (28-dic-2026): la revista del portal. Cualquier usuario logueado
// menos el Guardia (lo revisa NoticiaService). Se administran desde el
// banner informativo, en Configuraciones.
Route::middleware(['auth:sanctum', EmpresaActiva::class])
    ->get('/noticias', [NoticiaController::class, 'index']);
