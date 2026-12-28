<?php

namespace App\Modules\Noticias\Services;

use App\Modules\Auth\Models\Usuario;
use App\Modules\Configuraciones\Models\BannerInformativo;
use App\Modules\Configuraciones\Services\ConfiguracionService;
use Carbon\Carbon;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Noticias (pedido del usuario, 28-dic-2026): la revista del portal.
 *
 * Cada noticia es una pieza del banner informativo con En_Noticias = 1. Lo
 * que la pieza ya tenía (imagen, título, descripción) es la portada, el
 * titular y la bajada; la nota, la categoría y la fecha las agrega Sistemas
 * desde la misma pantalla del banner.
 *
 * LA VEN TODOS MENOS EL GUARDIA, sin importar la audiencia del aviso. La
 * audiencia decide a quién le salta el aviso al iniciar sesión; Noticias es
 * un archivo que cualquiera consulta cuando quiere, y el pedido fue
 * explícito: "visible para todos los roles, menos al guardia".
 *
 * No depende de Activo: una pieza oculta del aviso sigue en Noticias
 * mientras En_Noticias esté encendido (ver la migración del 28-dic).
 */
class NoticiaService
{
    /** Días en que una noticia lleva la marca "Nuevo". */
    public const DIAS_NUEVA = 14;

    public function __construct(protected ConfiguracionService $configuracionService) {}

    /**
     * @return array{noticias: array<int, array<string, mixed>>, categorias: array<int, string>}
     */
    public function listar(Usuario $usuario, int $idEmpresa): array
    {
        $this->verificarAcceso($usuario, $idEmpresa);

        $desdeNueva = Carbon::today()->subDays(self::DIAS_NUEVA - 1);

        $noticias = BannerInformativo::query()
            ->where('En_Noticias', 1)
            // Sin imagen ni video no hay portada: una tarjeta vacía en la
            // revista se ve como un error.
            ->whereNotNull('Ruta_Media')
            ->get()
            ->map(function (BannerInformativo $pieza) use ($desdeNueva) {
                $fecha = $this->fechaDePublicacion($pieza);

                return [
                    'id' => (int) $pieza->Id_Banner_Informativo,
                    // El titular y la bajada propios de la nota; si Sistemas
                    // no los escribió, los de la pieza del aviso.
                    'titulo' => $this->primeroConTexto($pieza->Noticia_Titulo, $pieza->Titulo),
                    'resumen' => $this->primeroConTexto($pieza->Noticia_Resumen, $pieza->Descripcion),
                    'texto' => $pieza->Noticia_Texto,
                    'categoria' => $pieza->Noticia_Categoria,
                    'fecha' => $fecha?->toDateString(),
                    'nueva' => $fecha !== null && $fecha->greaterThanOrEqualTo($desdeNueva),
                    'tipo_media' => $pieza->Tipo_Media,
                    'url_media' => $this->configuracionService->urlAbsolutaMedia($pieza->Ruta_Media),
                ];
            })
            // La más reciente primero; a igual fecha, la última subida.
            ->sort(fn (array $a, array $b) => [$b['fecha'] ?? '', $b['id']] <=> [$a['fecha'] ?? '', $a['id']])
            ->values()
            ->all();

        return [
            'noticias' => $noticias,
            'categorias' => BannerInformativo::CATEGORIAS_NOTICIA,
        ];
    }

    /**
     * Se bloquea solo a quien en esta empresa es ÚNICAMENTE Guardia. Si la
     * misma persona tiene además otro rol, ese rol sí ve Noticias.
     */
    protected function verificarAcceso(Usuario $usuario, int $idEmpresa): void
    {
        if ($usuario->Tipo_Usuario !== 'Interno') {
            return;
        }

        $roles = $usuario->usuarioEmpresas()
            ->where('Id_Empresa', $idEmpresa)
            ->where('Activo', true)
            ->with('rol')
            ->get()
            ->map(fn ($asignacion) => $asignacion->rol?->Nombre_Rol)
            ->filter()
            ->unique();

        if ($roles->isNotEmpty() && $roles->every(fn (string $rol) => $rol === 'Guardia')) {
            throw new AccessDeniedHttpException('La sección Noticias no está disponible para el rol Guardia.');
        }
    }

    private function primeroConTexto(?string ...$valores): ?string
    {
        foreach ($valores as $valor) {
            if ($valor !== null && trim($valor) !== '') {
                return $valor;
            }
        }

        return null;
    }

    /** Noticia_Fecha si Sistemas la puso; si no, el día en que se subió la pieza. */
    protected function fechaDePublicacion(BannerInformativo $pieza): ?Carbon
    {
        $valor = $pieza->Noticia_Fecha ?: $pieza->Fecha_Creacion;

        return $valor ? Carbon::parse($valor)->startOfDay() : null;
    }
}
