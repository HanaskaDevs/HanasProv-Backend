<?php

namespace App\Modules\Proveedores\Services;

use App\Modules\Auth\Models\Usuario;
use App\Shared\VerificaArchivoFisico;
use App\Modules\Documentos_Proveedor\Models\DocumentoProveedor;
use App\Modules\Documentos_Proveedor\Models\TipoDocumento;
use App\Modules\Documentos_Proveedor\Models\TipoDocumentoClaseExcluida;
use App\Modules\Documentos_Proveedor\Notifications\DocumentoRechazadoNotification;
use App\Modules\Documentos_Proveedor\Services\DocumentoProveedorService;
use App\Modules\Ficha_Productos\Models\DocumentoProducto;
use App\Modules\Ficha_Productos\Models\Producto;
use App\Modules\Proveedores\Models\CalificacionCampoFicha;
use App\Modules\Proveedores\Models\ClaseProveedor;
use App\Modules\Proveedores\Models\EstadoProveedor;
use App\Modules\Proveedores\Models\Proveedor;
use App\Modules\Proveedores\Models\ProveedorCuentaBancaria;
use App\Modules\Proveedores\Notifications\ProveedorAprobadoNotification;
use App\Modules\Proveedores\Notifications\ProveedorRechazadoNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Calificación de proveedores por un usuario interno (Calidad, con
 * Admin/Sistemas de apoyo, ver verificarPuedeCalificar):
 * la Ficha se califica CAMPO POR CAMPO (cada dato tiene su propio
 * Aprobado/Rechazado + observación si se rechaza -> ver
 * calificarCampoFicha), y cada documento cargado se califica de forma
 * individual también (mismo esquema, ver calificarDocumento).
 *
 * Deliberadamente separado de FichaProveedorService/DocumentoProveedorService:
 * esos dos son exclusivos del propio usuario Proveedor sobre SU PROPIA
 * ficha/documentación (resuelven todo desde el usuario autenticado). Este
 * servicio es lo opuesto: un usuario interno viendo/calificando la ficha
 * de CUALQUIER proveedor de su empresa, recibiendo el Id_Proveedor
 * explícito. Mezclar ambos hubiera significado parchear cada método con
 * "si es admin, salta esta validación" por todos lados.
 */
class CalificacionProveedorService
{
    use VerificaArchivoFisico;

    protected const DISCO = 'repositorio_proveedores';

    /**
     * Campos calificables de la Ficha (Sección 1) uno por uno + las 2
     * secciones que son de selección múltiple, esas se califican como
     * bloque completo (no tendría sentido calificar cada clase/categoría
     * marcada por separado). Esta lista es la fuente de verdad de qué
     * "Nombre_Campo" son válidos -> el front usa la misma lista (ver
     * CAMPOS_CALIFICABLES en el módulo de proveedores del front).
     */
    public const CAMPOS_SECCION1 = [
        'ruc', 'clase_contribuyente', 'razon_social', 'nombre_comercial',
        'email', 'telefono', 'direccion', 'ciudad', 'pagina_web',
        'representante_legal', 'correo_representante', 'telefono_representante',
        'contacto_venta', 'correo_venta', 'telefono_contacto_venta',
        'contacto_calidad', 'correo_calidad', 'telefono_contacto_calidad',
        'contacto_contabilidad', 'correo_contabilidad', 'telefono_contabilidad',
    ];

    public const CAMPO_CLASE = 'clase_proveedor';
    public const CAMPO_CATEGORIA = 'categoria_productos';

    // Los IDs de Estado_Proveedor (ASPIRANTE/APROBADO/RECHAZADO) viven en
    // el modelo EstadoProveedor, no acá: estaban duplicados como
    // constantes locales en este y otros 3 servicios.

    /**
     * Mismo mapeo que ETIQUETAS_CAMPOS_FICHA en
     * shared/constants/camposFichaProveedor.ts del front -> solo se usa
     * acá para armar un correo legible ("Razón social" en vez de
     * "razon_social"), no cambia ninguna validación.
     */
    protected const ETIQUETAS_CAMPOS_FICHA = [
        'ruc' => 'RUC',
        'clase_contribuyente' => 'Clase de contribuyente',
        'razon_social' => 'Razón social',
        'nombre_comercial' => 'Nombre comercial',
        'email' => 'Correo',
        'telefono' => 'Teléfono',
        'direccion' => 'Dirección',
        'ciudad' => 'Ciudad',
        'pagina_web' => 'Página web',
        'representante_legal' => 'Representante legal · Nombre',
        'correo_representante' => 'Representante legal · Correo',
        'telefono_representante' => 'Representante legal · Teléfono',
        'contacto_venta' => 'Contacto de ventas · Nombre',
        'correo_venta' => 'Contacto de ventas · Correo',
        'telefono_contacto_venta' => 'Contacto de ventas · Teléfono',
        'contacto_calidad' => 'Contacto de calidad · Nombre',
        'correo_calidad' => 'Contacto de calidad · Correo',
        'telefono_contacto_calidad' => 'Contacto de calidad · Teléfono',
        'contacto_contabilidad' => 'Contacto de contabilidad · Nombre',
        'correo_contabilidad' => 'Contacto de contabilidad · Correo',
        'telefono_contabilidad' => 'Contacto de contabilidad · Teléfono',
        'clase_proveedor' => 'Clase de Proveedor',
        'categoria_productos' => 'Categoría de Productos',
    ];

    public function obtenerFicha(Usuario $admin, int $idEmpresaActiva, int $idProveedor): Proveedor
    {
        $this->verificarPuedeCalificarFicha($admin, $idEmpresaActiva);

        return $this->proveedorDeLaEmpresa($idEmpresaActiva, $idProveedor)
            ->load(['clases', 'categoriasProducto', 'estado', 'calificacionesCampos']);
    }

    /**
     * Calificación GENERAL de la ficha, en un solo envío: Aprobar (todos
     * los campos quedan Aprobados) o Rechazar (el admin marcó ciertos
     * campos como inválidos, cada uno con su observación -> esos quedan
     * Rechazados, TODO el resto de campos que no se marcó queda
     * Aprobado, ya que el admin los revisó y no los señaló como
     * problema).
     *
     * Después de esto, la ficha queda "calificada" (Aprobada o
     * Rechazada) y el admin ya no puede volver a tocar nada acá hasta
     * que el proveedor corrija los campos rechazados -> eso reabre
     * automáticamente esos campos (ver FichaProveedorService::
     * reabrirRevisionSiEstabaRechazada), y ahí sí vuelve a estar
     * disponible para calificar de nuevo.
     */
    public function calificarFichaGeneral(
        Usuario $admin,
        int $idEmpresaActiva,
        int $idProveedor,
        bool $aprobado,
        array $camposRechazados = []
    ): Proveedor {
        $this->verificarPuedeCalificarFicha($admin, $idEmpresaActiva);

        $proveedor = $this->proveedorDeLaEmpresa($idEmpresaActiva, $idProveedor);

        if ($this->yaEstaCalificada($proveedor)) {
            throw ValidationException::withMessages([
                'ficha' => ['Esta ficha ya está calificada. Solo se puede volver a calificar cuando el proveedor corrija lo señalado.'],
            ]);
        }

        $todosLosCampos = [...self::CAMPOS_SECCION1, self::CAMPO_CLASE, self::CAMPO_CATEGORIA];
        $mapaRechazados = collect($camposRechazados)->keyBy('campo');

        foreach ($todosLosCampos as $campo) {
            $rechazo = $mapaRechazados->get($campo);

            CalificacionCampoFicha::updateOrCreate(
                ['Id_Proveedor' => $proveedor->Id_Proveedor, 'Nombre_Campo' => $campo],
                [
                    'Estado' => $rechazo ? 'Rechazado' : 'Aprobado',
                    'Comentario' => $rechazo['observacion'] ?? null,
                    'Calificado_Por' => $admin->Id_Usuario,
                    'Fecha_Calificacion' => now(),
                ]
            );
        }

        $this->activarSiCorrespondeAprobado($proveedor);

        return $proveedor->fresh(['clases', 'categoriasProducto', 'estado', 'calificacionesCampos']);
    }

    /**
     * true si la ficha ya tiene una calificación general puesta
     * (Aprobada o Rechazada) -> mientras sea así, calificarFichaGeneral()
     * se bloquea: el admin ya tomó una decisión, no hay nada más que
     * hacer hasta que el proveedor corrija.
     */
    protected function yaEstaCalificada(Proveedor $proveedor): bool
    {
        return $proveedor->fresh('calificacionesCampos')->estadoGeneralCalificacionFicha() !== null;
    }

    /**
     * Mismo shape que DocumentoProveedorService::obtenerChecklist(), pero
     * viendo el checklist de CUALQUIER proveedor (no "el mío") y con los
     * campos de calificación de cada documento incluidos.
     */
    public function obtenerChecklistDocumentos(Usuario $admin, int $idEmpresaActiva, int $idProveedor): array
    {
        $this->verificarPuedeCalificar($admin, $idEmpresaActiva);

        $proveedor = $this->proveedorDeLaEmpresa($idEmpresaActiva, $idProveedor);
        $esQuito = strcasecmp((string) $proveedor->Ciudad, 'Quito') === 0;

        $idsClases = $proveedor->clases()->pluck('Clase_Proveedor.Id_Clase_Proveedor');
        $idsExcluidosPorClase = $idsClases->isEmpty()
            ? collect()
            : TipoDocumentoClaseExcluida::where('Activo', 1)->whereIn('Id_Clase_Proveedor', $idsClases)->pluck('Id_Tipo_Documento');

        $tipos = TipoDocumento::where('Activo', 1)
            ->where(function ($query) use ($esQuito) {
                $query->where('Requiere_Solo_Quito', 0)->where('Requiere_Excepto_Quito', 0);
                if ($esQuito) {
                    $query->orWhere('Requiere_Solo_Quito', 1);
                } else {
                    $query->orWhere('Requiere_Excepto_Quito', 1);
                }
            })
            ->when($idsExcluidosPorClase->isNotEmpty(), fn ($query) => $query->whereNotIn('Id_Tipo_Documento', $idsExcluidosPorClase))
            ->with(['documentosProveedor' => function ($query) use ($proveedor) {
                $query->where('Id_Proveedor', $proveedor->Id_Proveedor)
                    ->where('Activo', 1)
                    ->with('archivo');
            }])
            ->orderBy('Categoria')
            ->get();

        return [
            'razon_social' => $proveedor->Razon_Social,
            'documentacion_registrada' => $proveedor->Fecha_Registro_Documentacion !== null,
            // Lo que de verdad le falta o tiene vencido (12-nov-2026): el aviso
            // de Calidad decía "probablemente le falten documentos" solo porque
            // no presionó "Registrar documentación", aunque tuviera todos
            // subidos y el problema fuera uno vencido (ej. LUAE de ALIMEC).
            // Mismo cálculo que la calificación de recepciones.
            'pendientes_documentacion' => app(DocumentoProveedorService::class)->pendientesDeDocumentacion($proveedor),
            // true = ya se calificaron todos y el admin confirmó con
            // "Registrar calificación" -> queda de solo lectura hasta que
            // el proveedor corrija algún documento rechazado (eso resetea
            // este campo, ver DocumentoProveedorService::reemplazarDocumento).
            'calificacion_documentos_registrada' => $proveedor->Fecha_Registro_Calificacion_Documentos !== null,
            'documentos' => $tipos->map(fn (TipoDocumento $tipo) => [
                'id_tipo_documento' => $tipo->Id_Tipo_Documento,
                'categoria' => $tipo->Categoria,
                'nombre_documento' => $tipo->Nombre_Documento,
                // Internacional: todo opcional (DocumentoProveedorService::exigeDocumentosObligatorios).
                'obligatorio' => DocumentoProveedorService::exigeDocumentosObligatorios($proveedor) && (bool) $tipo->Obligatorio,
                // LUAE (26-oct-2026): las cargadas antes de que se pidiera
                // la fecha no la tienen, y quien califica la escribe acá
                // (ver asignarFechaCaducidadDocumentoProveedor).
                'requiere_fecha_caducidad' => (bool) $tipo->Requiere_Fecha_Caducidad,
                // Plan de contingencia Niño: se ve y se descarga, pero no
                // se califica (ver TipoDocumento::esInformativo).
                'informativo' => $tipo->esInformativo(),
                // Solo en el Certificado bancario: los datos que el
                // proveedor declaró junto al PDF. Sin esto, el admin
                // aprobaba el PDF a ciegas y no tenía forma de verificar
                // que el banco/cuenta declarados (que son los que se
                // postean a BC) coincidan con lo que dice el documento.
                'datos_bancarios' => $tipo->Codigo_Archivo === DocumentoProveedorService::CODIGO_CERTIFICADO_BANCARIO
                    ? $this->datosBancariosDeclarados($proveedor)
                    : null,
                'documentos' => $tipo->documentosProveedor->map(fn (DocumentoProveedor $doc) => [
                    'id_documento_proveedor' => $doc->Id_Documento_Proveedor,
                    'nombre_original' => $doc->archivo->Nombre_Original,
                    'fecha_caducidad' => $doc->Fecha_Caducidad?->toDateString(),
                    'fecha_subida' => $doc->Fecha_Creacion?->toIso8601String(),
                    'estado_calificacion' => $doc->Estado_Calificacion,
                    'comentario_calificacion' => $doc->Comentario_Calificacion,
                    'fecha_calificacion' => $doc->Fecha_Calificacion?->toIso8601String(),
                ])->values(),
            ])->values(),
        ];
    }

    /**
     * Banco / tipo de cuenta / nro de cuenta que declaró el proveedor,
     * para que el admin los contraste con el PDF del certificado antes
     * de aprobarlo. null = todavía no los registró.
     *
     * Acá SÍ se incluye el Codigo_BC del banco (a diferencia de lo que
     * ve el proveedor): es información útil para soporte cuando haya que
     * revisar por qué un posteo a BC falló, y solo la ven Admin/Calidad.
     */
    protected function datosBancariosDeclarados(Proveedor $proveedor): ?array
    {
        $cuenta = ProveedorCuentaBancaria::with('banco')
            ->where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->first();

        if (! $cuenta) {
            return null;
        }

        return [
            'nombre_banco' => $cuenta->banco?->Nombre_Banco,
            'codigo_bc_banco' => $cuenta->banco?->Codigo_BC,
            'tipo_cuenta' => $cuenta->Tipo_Cuenta,
            'nro_cuenta' => $cuenta->Nro_Cuenta,
            'fecha_registro' => $cuenta->Fecha_Modificacion?->format('Y-m-d H:i'),
        ];
    }

    public function calificarDocumento(
        Usuario $admin,
        int $idEmpresaActiva,
        int $idDocumentoProveedor,
        bool $aprobado,
        ?string $observacion
    ): DocumentoProveedor {
        $this->verificarPuedeCalificar($admin, $idEmpresaActiva);

        $documento = DocumentoProveedor::whereHas(
            'proveedor',
            fn ($q) => $q->where('Id_Empresa', $idEmpresaActiva)
        )
            ->where('Activo', 1)
            ->with('archivo', 'tipoDocumento', 'proveedor')
            ->findOrFail($idDocumentoProveedor);

        if ($documento->tipoDocumento?->esInformativo()) {
            throw ValidationException::withMessages([
                'documento' => ['Este documento es informativo: no se califica.'],
            ]);
        }

        /*
         * La calificación registrada bloquea VOLVER a calificar lo ya
         * decidido, no calificar por primera vez (15-dic-2026). Un documento
         * que el proveedor subió después de que se registró la calificación
         * (una renovación, uno que le faltaba) llega sin calificar: con el
         * bloqueo de antes nadie lo podía revisar nunca -había 9 así en
         * producción, de 3 proveedores, el más viejo del 25-oct-.
         */
        if ($documento->proveedor->Fecha_Registro_Calificacion_Documentos !== null
            && $documento->Estado_Calificacion !== null) {
            throw ValidationException::withMessages([
                'documento' => ['Ya registraste la calificación de documentos. Solo se puede volver a calificar cuando el proveedor corrija algo rechazado.'],
            ]);
        }

        /*
         * No se aprueba sin la fecha de caducidad (26-oct-2026): las LUAE
         * cargadas antes de que se pidiera la fecha no la tienen, y quien
         * califica la escribe antes de aprobar (ver
         * asignarFechaCaducidadDocumentoProveedor). Rechazar sí se puede.
         */
        if ($aprobado && $documento->tipoDocumento?->Requiere_Fecha_Caducidad && $documento->Fecha_Caducidad === null) {
            throw ValidationException::withMessages([
                'documento' => ['Falta la fecha de caducidad de '.$documento->tipoDocumento->Nombre_Documento
                    .'. Tómala del documento y guárdala antes de aprobarlo.'],
            ]);
        }

        // Un documento ya vencido no se aprueba (12-nov-2026): el proveedor
        // tiene que subir el renovado. Rechazarlo sí se puede.
        if ($aprobado && $documento->Fecha_Caducidad !== null && $documento->Fecha_Caducidad->lt(now()->startOfDay())) {
            throw ValidationException::withMessages([
                'documento' => [($documento->tipoDocumento?->Nombre_Documento ?? 'Este documento')
                    .' venció el '.$documento->Fecha_Caducidad->format('d/m/Y')
                    .'. No se puede aprobar: el proveedor tiene que subir el documento renovado.'],
            ]);
        }

        // Para no repetir el aviso si Calidad vuelve a guardar el mismo
        // rechazo sin cambiar nada (ver avisarDocumentoRechazado).
        $yaEstabaRechazadoIgual = $documento->Estado_Calificacion === 'Rechazado'
            && trim((string) $documento->Comentario_Calificacion) === trim((string) $observacion);

        $documento->forceFill([
            'Estado_Calificacion' => $aprobado ? 'Aprobado' : 'Rechazado',
            'Comentario_Calificacion' => $observacion,
            'Calificado_Por' => $admin->Id_Usuario,
            'Fecha_Calificacion' => now(),
        ])->save();

        // Mientras el proveedor no confirme que ya corrigió TODO lo
        // rechazado (con "Registrar documentación actualizada"), este
        // documento y cualquier otro no-Aprobado quedan editables para
        // él -> ver DocumentoProveedorService::puedeEditarDocumento().
        if (! $aprobado) {
            $documento->proveedor->forceFill(['Correcciones_Pendientes' => true])->save();

            if (! $yaEstabaRechazadoIgual) {
                $this->avisarDocumentoRechazado($documento);
            }
        } else {
            $this->activarSiCorrespondeAprobado($documento->proveedor);
        }

        return $documento->fresh(['archivo', 'tipoDocumento']);
    }

    /**
     * Escribe la fecha de caducidad de un documento del proveedor que la
     * pide y no la tiene (26-oct-2026): las LUAE se cargaron sin fecha hasta
     * que se empezó a pedir. La fecha la toma del propio documento quien
     * califica:
     *  - sin calificar: Calidad, Admin o Sistemas, antes de aprobarla (sin
     *    ella calificarDocumento no deja aprobar);
     *  - ya aprobada: Admin o Calidad (también Sistemas, como en todo lo de
     *    calificación). Por eso NO se frena con la calificación registrada,
     *    a diferencia de calificarDocumento: no cambia el veredicto.
     *
     * Solo para tipos que piden fecha: un documento sin vencimiento no
     * puede empezar a vencer por error.
     *
     * @return array{id_documento_proveedor: int, fecha_caducidad: string}
     */
    public function asignarFechaCaducidadDocumentoProveedor(
        Usuario $admin,
        int $idEmpresaActiva,
        int $idDocumentoProveedor,
        string $fecha
    ): array {
        $this->verificarPuedeCalificar($admin, $idEmpresaActiva);

        $validada = validator(['fecha_caducidad' => $fecha], [
            'fecha_caducidad' => ['required', 'date_format:Y-m-d'],
        ], [
            'fecha_caducidad.date_format' => 'Indica la fecha completa: día, mes y año.',
        ])->validate()['fecha_caducidad'];

        $documento = DocumentoProveedor::whereHas('proveedor', fn ($q) => $q->where('Id_Empresa', $idEmpresaActiva))
            ->where('Activo', 1)
            ->with('tipoDocumento')
            ->findOrFail($idDocumentoProveedor);

        if (! $documento->tipoDocumento?->Requiere_Fecha_Caducidad) {
            throw ValidationException::withMessages([
                'fecha_caducidad' => ['Este documento no lleva fecha de caducidad.'],
            ]);
        }

        $documento->forceFill([
            'Fecha_Caducidad' => $validada,
            'Modificado_Por' => $admin->Id_Usuario,
            'Fecha_Modificacion' => now(),
        ])->save();

        return [
            'id_documento_proveedor' => $documento->Id_Documento_Proveedor,
            'fecha_caducidad' => $documento->Fecha_Caducidad->toDateString(),
        ];
    }

    /**
     * Confirma la calificación de documentos: exige que TODOS los
     * documentos activos del proveedor ya tengan Estado_Calificacion
     * puesto (no puede quedar ninguno "Pendiente"). Después de esto, la
     * sección pasa a ser de solo consulta -> ver
     * calificacion_documentos_registrada en obtenerChecklistDocumentos.
     */
    public function registrarCalificacionDocumentos(Usuario $admin, int $idEmpresaActiva, int $idProveedor): void
    {
        $this->verificarPuedeCalificar($admin, $idEmpresaActiva);

        $proveedor = $this->proveedorDeLaEmpresa($idEmpresaActiva, $idProveedor);

        if ($proveedor->Fecha_Registro_Calificacion_Documentos !== null) {
            throw ValidationException::withMessages([
                'documentos' => ['Ya habías registrado esta calificación.'],
            ]);
        }

        $totalDocumentos = DocumentoProveedor::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->count();

        if ($totalDocumentos === 0) {
            throw ValidationException::withMessages([
                'documentos' => ['El proveedor todavía no cargó ningún documento.'],
            ]);
        }

        $pendientes = DocumentoProveedor::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->whereNull('Estado_Calificacion')
            ->count();

        if ($pendientes > 0) {
            throw ValidationException::withMessages([
                'documentos' => ["Todavía te falta calificar {$pendientes} documento(s)."],
            ]);
        }

        $proveedor->forceFill(['Fecha_Registro_Calificacion_Documentos' => now()])->save();
    }

    /**
     * Igual que DocumentoProveedorService::descargar(), pero con
     * Content-Disposition "inline" en vez de "attachment" -> el navegador
     * lo muestra directo en el visor de PDF integrado del admin en vez de
     * forzar la descarga, y sin la restricción de "solo mis documentos".
     */
    public function verDocumentoInline(Usuario $admin, int $idEmpresaActiva, int $idDocumentoProveedor)
    {
        $this->verificarPuedeCalificar($admin, $idEmpresaActiva);

        $documento = DocumentoProveedor::whereHas(
            'proveedor',
            fn ($q) => $q->where('Id_Empresa', $idEmpresaActiva)
        )
            ->with('archivo')
            ->findOrFail($idDocumentoProveedor);

        $rutaCompleta = Storage::disk(self::DISCO)->path($documento->archivo->Ruta_Almacenamiento);

        $this->verificarArchivoEntregable($rutaCompleta);

        return response()->file($rutaCompleta, [
            'Content-Type' => $documento->archivo->Tipo_Mime,
            'Content-Disposition' => 'inline; filename="'.$documento->archivo->Nombre_Original.'"',
        ]);
    }

    /**
     * Productos del proveedor con sus documentos, para que el admin los
     * revise y califique uno por uno. Solo se listan los que el
     * proveedor ya "Registró" (Bloqueado=1) -> mientras no los registre,
     * no hay nada que calificar todavía (ver ProductoService::registrar).
     */
    public function obtenerProductosCalificacion(Usuario $admin, int $idEmpresaActiva, int $idProveedor): array
    {
        $this->verificarPuedeCalificar($admin, $idEmpresaActiva);

        $proveedor = $this->proveedorDeLaEmpresa($idEmpresaActiva, $idProveedor);

        $productos = Producto::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->where('Bloqueado', 1)
            ->with(['unidadPresentacion', 'documentos' => function ($query) {
                $query->where('Activo', 1)->with('archivo', 'tipoDocumento');
            }])
            ->get();

        return [
            'razon_social' => $proveedor->Razon_Social,
            // true = ya se calificaron todos los que estaban en revisión
            // y el admin confirmó con "Registrar calificación" -> queda
            // de solo lectura hasta que se reabra.
            'calificacion_productos_registrada' => $proveedor->Fecha_Registro_Calificacion_Productos !== null,
            'productos' => $productos->map(fn (Producto $producto) => [
                'id_producto' => $producto->Id_Producto,
                'nombre_producto' => $producto->Nombre_Producto,
                // Perecibles / No_Perecibles / Fruver: en Fruver la
                // Notificación sanitaria es opcional, así que Calidad tiene
                // que ver la categoría para entender por qué no está.
                'clasificacion' => $producto->Clasificacion,
                'oculto_proveedor' => (bool) $producto->Oculto_Proveedor,
                'codigo_barras' => $producto->Codigo_Barras,
                'unidad_presentacion' => $producto->unidadPresentacion?->Nombre_Unidad,
                'precio' => $producto->Precio,
                'estado_calificacion' => $producto->Estado_Calificacion,
                'comentario_calificacion' => $producto->Comentario_Calificacion,
                'fecha_calificacion' => $producto->Fecha_Calificacion?->toIso8601String(),
                'documentos' => $producto->documentos->map(fn ($doc) => [
                    'id_documento_producto' => $doc->Id_Documento_Producto,
                    'nombre_documento' => $doc->tipoDocumento->Nombre_Documento,
                    'nombre_original' => $doc->archivo->Nombre_Original,
                    // Caducidad (23-oct-2026): Calidad la ve, y si el tipo
                    // la exige y falta (análisis cargados antes de que se
                    // pidiera), la completa antes de aprobar.
                    'fecha_caducidad' => $doc->Fecha_Caducidad?->toDateString(),
                    'requiere_fecha_caducidad' => (bool) $doc->tipoDocumento->Requiere_Fecha_Caducidad,
                ])->values(),
            ])->values(),
        ];
    }

    /**
     * Calidad escribe la fecha de caducidad de un documento de producto
     * que no la tiene (23-oct-2026): los análisis de producto se cargaron
     * sin fecha hasta que se empezó a pedir, y no se puede aprobar el
     * producto sin ella. La fecha la toma del propio documento.
     *
     * @return array{id_documento_producto: int, fecha_caducidad: string}
     */
    public function asignarFechaCaducidadDocumentoProducto(
        Usuario $admin,
        int $idEmpresaActiva,
        int $idDocumentoProducto,
        string $fecha
    ): array {
        $this->verificarPuedeCalificar($admin, $idEmpresaActiva);

        $validada = validator(['fecha_caducidad' => $fecha], [
            'fecha_caducidad' => ['required', 'date_format:Y-m-d'],
        ], [
            'fecha_caducidad.date_format' => 'Indica la fecha completa: día, mes y año.',
        ])->validate()['fecha_caducidad'];

        $documento = DocumentoProducto::whereHas('producto.proveedor', fn ($q) => $q->where('Id_Empresa', $idEmpresaActiva))
            ->where('Activo', 1)
            ->findOrFail($idDocumentoProducto);

        $documento->forceFill([
            'Fecha_Caducidad' => $validada,
            'Modificado_Por' => $admin->Id_Usuario,
            'Fecha_Modificacion' => now(),
        ])->save();

        return [
            'id_documento_producto' => $documento->Id_Documento_Producto,
            'fecha_caducidad' => $documento->Fecha_Caducidad->toDateString(),
        ];
    }

    /**
     * Califica UN producto puntual. Mismo esquema Aprobado/Rechazado +
     * observación obligatoria al rechazar que ya usamos en documentos.
     */
    public function calificarProducto(
        Usuario $admin,
        int $idEmpresaActiva,
        int $idProducto,
        bool $aprobado,
        ?string $observacion
    ): Producto {
        /*
         * SEGUNDO paso del circuito (23-sep-2026). Antes calificaban solo
         * Admin y Sistemas; ahora el dueño de esta etapa es CALIDAD, con
         * Admin y Sistemas habilitados también -pedido explícito del
         * usuario: "admin pueden aprobar tanto en el proceso de compras
         * como en el de calidad"-.
         */
        $this->verificarPuedeCalificar($admin, $idEmpresaActiva);

        $producto = Producto::whereHas(
            'proveedor',
            fn ($q) => $q->where('Id_Empresa', $idEmpresaActiva)
        )
            ->where('Activo', 1)
            ->with('proveedor')
            ->findOrFail($idProducto);

        /*
         * No se puede calificar lo que Compras todavía no miró. Sin esta
         * comprobación, Calidad podría aprobar desde su pantalla un
         * producto recién enviado y el paso de Compras quedaría en
         * adorno: el circuito nuevo dejaría de tener efecto sin que nadie
         * se entere.
         */
        if ($producto->Etapa_Aprobacion !== Producto::ETAPA_CALIDAD) {
            throw ValidationException::withMessages([
                'producto' => ['Este producto todavía está en revisión de Compras. Calidad lo puede calificar recién cuando Compras lo apruebe.'],
            ]);
        }

        if ($producto->proveedor->Fecha_Registro_Calificacion_Productos !== null) {
            throw ValidationException::withMessages([
                'producto' => ['Ya registraste la calificación de productos. Solo se puede volver a calificar cuando se reabra.'],
            ]);
        }

        /*
         * No se aprueba con una fecha de caducidad faltante (23-oct-2026):
         * los análisis de producto cargados antes de que se pidiera la fecha
         * no la tienen, y Calidad la tiene que completar antes (ver
         * asignarFechaCaducidadDocumentoProducto). Devolverlo sí se puede.
         */
        if ($aprobado) {
            $sinFecha = DocumentoProducto::where('Id_Producto', $producto->Id_Producto)
                ->where('Activo', 1)
                ->whereNull('Fecha_Caducidad')
                ->whereHas('tipoDocumento', fn ($q) => $q->where('Requiere_Fecha_Caducidad', 1))
                ->with('tipoDocumento')
                ->get();

            if ($sinFecha->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'producto' => ['Falta la fecha de caducidad de: '
                        .$sinFecha->map(fn ($d) => $d->tipoDocumento->Nombre_Documento)->unique()->implode(', ')
                        .'. Agrégala antes de aprobar el producto.'],
                ]);
            }
        }

        $producto->forceFill([
            'Estado_Calificacion' => $aprobado ? 'Aprobado' : 'Rechazado',
            // La etapa queda en Calidad: si se rechazó, es lo que le dice
            // al proveedor QUIÉN se lo rechazó. Al reenviarlo, registrar()
            // lo devuelve a la etapa de Compras.
            'Etapa_Aprobacion' => Producto::ETAPA_CALIDAD,
            'Comentario_Calificacion' => $observacion,
            'Calificado_Por' => $admin->Id_Usuario,
            'Fecha_Calificacion' => now(),
        ])->save();

        // Mientras el proveedor no confirme que ya corrigió TODO lo
        // rechazado (con "Registrar productos actualizados"), el
        // documento de ese producto puntual queda editable para él ->
        // ver ProductoService::puedeEditarProducto().
        if (! $aprobado) {
            $producto->proveedor->forceFill(['Correcciones_Pendientes_Productos' => true])->save();
        } else {
            $this->activarSiCorrespondeAprobado($producto->proveedor);
        }

        return $producto->fresh();
    }

    /**
     * Confirma la calificación de productos: exige que TODOS los
     * productos actualmente en revisión (Bloqueado=1, sin importar de
     * qué lote sean -> pueden coexistir varios en paralelo) ya tengan
     * Estado_Calificacion puesto (no puede quedar ninguno "Pendiente").
     * Después de esto, la sección pasa a ser de solo consulta.
     */
    public function registrarCalificacionProductos(Usuario $admin, int $idEmpresaActiva, int $idProveedor): void
    {
        $this->verificarPuedeCalificar($admin, $idEmpresaActiva);

        $proveedor = $this->proveedorDeLaEmpresa($idEmpresaActiva, $idProveedor);

        if ($proveedor->Fecha_Registro_Calificacion_Productos !== null) {
            throw ValidationException::withMessages([
                'productos' => ['Ya habías registrado esta calificación.'],
            ]);
        }

        $totalProductos = Producto::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->where('Bloqueado', 1)
            ->count();

        if ($totalProductos === 0) {
            throw ValidationException::withMessages([
                'productos' => ['No hay productos en revisión para registrar.'],
            ]);
        }

        $pendientes = Producto::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->where('Bloqueado', 1)
            ->where('Estado_Calificacion', 'Pendiente')
            ->count();

        if ($pendientes > 0) {
            throw ValidationException::withMessages([
                'productos' => ["Todavía te falta calificar {$pendientes} producto(s)."],
            ]);
        }

        $proveedor->forceFill(['Fecha_Registro_Calificacion_Productos' => now()])->save();

        // Este es el ÚLTIMO paso de la revisión (ficha y documentación ya
        // se calificaron antes) -> es el único punto donde tiene sentido
        // dar un veredicto final (Aprobado o Rechazado) y notificar por
        // correo, porque recién acá se sabe con certeza si quedó algún
        // producto aprobado o no.
        $this->resolverVeredictoFinal($proveedor, $admin);
    }

    /**
     * Igual que verDocumentoInline, pero para un documento de PRODUCTO
     * en vez de un documento de la ficha general.
     */
    public function verDocumentoProductoInline(Usuario $admin, int $idEmpresaActiva, int $idDocumentoProducto)
    {
        // Mismo permiso que calificar el producto: no se puede juzgar una
        // ficha técnica sin poder abrirla.
        $this->verificarPuedeCalificar($admin, $idEmpresaActiva);

        $documento = \App\Modules\Ficha_Productos\Models\DocumentoProducto::whereHas(
            'producto.proveedor',
            fn ($q) => $q->where('Id_Empresa', $idEmpresaActiva)
        )
            ->with('archivo')
            ->findOrFail($idDocumentoProducto);

        $rutaCompleta = Storage::disk(self::DISCO)->path($documento->archivo->Ruta_Almacenamiento);

        $this->verificarArchivoEntregable($rutaCompleta);

        return response()->file($rutaCompleta, [
            'Content-Type' => $documento->archivo->Tipo_Mime,
            'Content-Disposition' => 'inline; filename="'.$documento->archivo->Nombre_Original.'"',
        ]);
    }

    /**
     * "Aspirante" -> "Aprobado" automático, apenas se cumplen las 3
     * condiciones: Ficha aprobada, Documentación aprobada (todo lo
     * cargado, calificado y sin ningún rechazo activo) y AL MENOS UN
     * producto aprobado (no hace falta que sean todos). Se llama desde
     * cada punto que podría ser "el último que faltaba" -> calificar la
     * ficha, calificar un documento, calificar un producto.
     *
     * Nunca DEGRADA el estado acá (si algo se rechaza después, eso no es
     * responsabilidad de este método) -> solo promueve hacia adelante, y
     * solo si todavía está en Aspirante (no pisa un estado manual que
     * un admin haya puesto a mano, ej. Suspendido).
     */
    /**
     * Barrido de reconciliación: activarSiCorrespondeAprobado() solo se
     * dispara como efecto secundario de calificar ficha/documento/
     * producto -> si la ÚLTIMA calificación que completó las 3
     * condiciones a la vez no fue, por lo que sea, la que terminó
     * cumpliéndolas todas juntas (ej. algún orden particular, o un
     * cambio manual en la base), el proveedor se queda atascado en
     * Aspirante para siempre, aunque en verdad ya cumpla todo. Este
     * método revisa a todos los Aspirantes y los vuelve a evaluar,
     * sin importar qué haya pasado antes. Pensado para correrse desde
     * un comando artisan (ver ReconciliarEstadosProveedoresCommand),
     * a mano cuando se detecte un caso así.
     *
     * @param callable(Proveedor, array): void|null $onDiagnostico Se
     *        llama con el proveedor y su diagnóstico ANTES de intentar
     *        activarlo, para poder loguear/imprimir qué condición es
     *        la que está fallando en cada caso (ver el comando).
     */
    public function reconciliarEstadosAspirantes(?callable $onDiagnostico = null): int
    {
        $activados = 0;

        Proveedor::where('Id_Estado_Proveedor', EstadoProveedor::ASPIRANTE)
            ->where('Activo', 1)
            ->get()
            ->each(function (Proveedor $proveedor) use (&$activados, $onDiagnostico) {
                $diagnostico = $this->diagnosticarCondicionesAprobado($proveedor);

                if ($onDiagnostico) {
                    $onDiagnostico($proveedor, $diagnostico);
                }

                $this->activarSiCorrespondeAprobado($proveedor);

                if ($proveedor->fresh()->Id_Estado_Proveedor === EstadoProveedor::APROBADO) {
                    $activados++;
                }
            });

        return $activados;
    }

    /**
     * Calcula las condiciones para pasar a Aprobado, SIN escribir
     * nada -> separado de activarSiCorrespondeAprobado() para poder
     * mostrar el detalle de cada una (qué pasó y por qué) desde el
     * comando de diagnóstico, en vez de solo un sí/no.
     *
     * 'requiere_productos' (pedido explícito del usuario, 09-sep-2026):
     * un proveedor de SERVICIOS se aprueba solo con ficha +
     * documentación, sin productos aprobados -> no carga catálogo de
     * productos, así que exigírselo lo dejaba trabado en Aspirante para
     * siempre. 'hay_producto_aprobado' sigue reportando la realidad
     * (útil para el diagnóstico); es 'requiere_productos' lo que decide
     * si esa condición pesa o no.
     *
     * @return array{ficha_aprobada: bool, documentacion_aprobada: bool, total_documentos: int, documentos_no_aprobados: int, hay_producto_aprobado: bool, requiere_productos: bool, es_solo_servicios: bool}
     */
    public function diagnosticarCondicionesAprobado(Proveedor $proveedor): array
    {
        $fichaAprobada = $proveedor->fresh('calificacionesCampos')->estadoGeneralCalificacionFicha() === 'Aprobado';

        // El informativo (Plan de contingencia Niño) nace resuelto: si
        // contara, un proveedor que subió SOLO eso tendría la
        // documentación "aprobada" sin haber presentado nada calificable.
        $totalDocumentos = DocumentoProveedor::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->whereHas('tipoDocumento', fn ($query) => $query->where(function ($q) {
                $q->whereNull('Codigo_Archivo')
                    ->orWhere('Codigo_Archivo', '<>', TipoDocumento::CODIGO_PLAN_CONTINGENCIA_NINO);
            }))
            ->count();
        $documentosNoAprobados = DocumentoProveedor::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->where(function ($query) {
                $query->whereNull('Estado_Calificacion')->orWhere('Estado_Calificacion', 'Rechazado');
            })
            ->count();
        /*
         * Además, tienen que estar TODOS los obligatorios que le tocan
         * (28-dic-2026). Antes bastaba con que lo cargado estuviera aprobado:
         * MUNDO GRAFIC (solo Servicio, sin productos que exigir) subió 3 de
         * sus 7 obligatorios, Calidad aprobó esos 3 y el portal lo aprobó
         * solo; los otros 4 llegaron después y quedaron sin revisar con el
         * proveedor ya aprobado. Internacional: no tiene obligatorios (ver
         * DocumentoProveedorService::exigeDocumentosObligatorios).
         */
        $idsTiposCargados = DocumentoProveedor::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->pluck('Id_Tipo_Documento')
            ->unique();
        $obligatoriosFaltantes = app(DocumentoProveedorService::class)
            ->tiposObligatoriosAplicables($proveedor)
            ->reject(fn (TipoDocumento $tipo) => $idsTiposCargados->contains($tipo->Id_Tipo_Documento))
            ->pluck('Nombre_Documento')
            ->values()
            ->all();

        $documentacionAprobada = $totalDocumentos > 0
            && $documentosNoAprobados === 0
            && $obligatoriosFaltantes === [];

        $hayProductoAprobado = Producto::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->where('Estado_Calificacion', 'Aprobado')
            ->exists();

        $esSoloServicios = $this->esSoloServicios($proveedor);

        return [
            'ficha_aprobada' => $fichaAprobada,
            'documentacion_aprobada' => $documentacionAprobada,
            'total_documentos' => $totalDocumentos,
            'documentos_no_aprobados' => $documentosNoAprobados,
            'documentos_obligatorios_faltantes' => $obligatoriosFaltantes,
            'hay_producto_aprobado' => $hayProductoAprobado,
            'requiere_productos' => ! $esSoloServicios,
            'es_solo_servicios' => $esSoloServicios,
        ];
    }

    /**
     * True solo si TODAS las clases del proveedor son "Servicio". Un
     * proveedor mixto (ej. Servicio + Comercializador) SÍ vende
     * productos, así que se le siguen exigiendo -> exceptuarlo por tener
     * "Servicio" entre varias clases le dejaría pasar un catálogo sin
     * calificar.
     *
     * Sin clases cargadas devuelve false (= sí requiere productos): es
     * el criterio conservador, no auto-aprobar a alguien cuya ficha
     * todavía no está completa.
     */
    protected function esSoloServicios(Proveedor $proveedor): bool
    {
        $clases = $proveedor->fresh('clases')->clases;

        if ($clases->isEmpty()) {
            return false;
        }

        return $clases->every(fn ($clase) => $clase->Nombre_Clase === ClaseProveedor::SERVICIO);
    }

    /**
     * ¿Se cumplen todas las condiciones que aplican a ESTE proveedor?
     * La de productos solo pesa si le corresponde (ver
     * diagnosticarCondicionesAprobado).
     */
    protected function cumpleCondicionesAprobado(array $diagnostico): bool
    {
        if (! $diagnostico['ficha_aprobada'] || ! $diagnostico['documentacion_aprobada']) {
            return false;
        }

        return ! $diagnostico['requiere_productos'] || $diagnostico['hay_producto_aprobado'];
    }

    protected function activarSiCorrespondeAprobado(Proveedor $proveedor): void
    {
        $proveedor->refresh();

        /*
         * Se entra a Aprobado desde DOS estados (23-sep-2026):
         *
         *  - ASPIRANTE: el alta normal.
         *  - SUSPENDIDO: el proveedor al que se le venció la documentación
         *    y ya la regularizó. Antes esto no existía y el estado no se
         *    movía nunca: Calidad aprobaba todo y el portal seguía
         *    mostrándolo suspendido, tanto al personal interno como al
         *    propio proveedor, sin forma de destrabarlo salvo a mano.
         */
        $reactivable = in_array(
            $proveedor->Id_Estado_Proveedor,
            [EstadoProveedor::ASPIRANTE, EstadoProveedor::SUSPENDIDO],
            true
        );

        if (! $reactivable) {
            return;
        }

        /*
         * OJO CON EL SUSPENDIDO: un documento puede estar APROBADO y
         * VENCIDO a la vez. Si solo se miraran las calificaciones, un
         * proveedor suspendido por vencimiento cumpliría las condiciones
         * al instante, volvería a Aprobado, y el comando de la mañana
         * siguiente lo suspendería otra vez -un ida y vuelta diario, con
         * su correo cada vez-. Por eso acá se exige además que no le quede
         * ningún documento vencido.
         */
        if ($proveedor->Id_Estado_Proveedor === EstadoProveedor::SUSPENDIDO
            && $this->tieneDocumentosVencidos($proveedor)) {
            return;
        }

        $diagnostico = $this->diagnosticarCondicionesAprobado($proveedor);

        if (! $this->cumpleCondicionesAprobado($diagnostico)) {
            return;
        }

        $proveedor->forceFill([
            'Id_Estado_Proveedor' => EstadoProveedor::APROBADO,
            'Fecha_Aprobacion' => now(),
        ])->save();

        $this->notificarProveedorAprobado($proveedor);

        // Registro en Business Central. Va DESPUÉS de guardar la
        // aprobación y de notificar: si BC está caído o rechaza algo, el
        // proveedor igual queda aprobado en el portal y el error se
        // guarda en Error_Posteo_BC para reintentarlo. El servicio ya
        // atrapa todo internamente, no lanza.
        app(SincronizacionProveedorBcService::class)
            ->sincronizarSiCorresponde($proveedor->load(['clases', 'empresa']));
    }

    /**
     * Veredicto final al cerrar la calificación de productos (ver
     * registrarCalificacionProductos, único llamador): si ya se cumplen
     * las 3 condiciones, aprueba (por si por algún camino no se había
     * disparado todavía). Si no se cumplen porque la ficha quedó
     * rechazada, o algún documento quedó rechazado, o ningún producto
     * quedó aprobado, rechaza formalmente al proveedor (hasta ahora
     * Id_Estado_Proveedor nunca pasaba a Rechazado de forma automática)
     * y le notifica por correo el detalle de qué se rechazó y por qué.
     */
    protected function resolverVeredictoFinal(Proveedor $proveedor, Usuario $admin): void
    {
        $proveedor->refresh();

        // Mismo criterio que activarSiCorrespondeAprobado: el suspendido
        // que regulariza también tiene que poder volver a Aprobado.
        if (! in_array($proveedor->Id_Estado_Proveedor, [EstadoProveedor::ASPIRANTE, EstadoProveedor::SUSPENDIDO], true)) {
            return;
        }

        $diagnostico = $this->diagnosticarCondicionesAprobado($proveedor);

        if ($this->cumpleCondicionesAprobado($diagnostico)) {
            $this->activarSiCorrespondeAprobado($proveedor);

            return;
        }

        $fichaRechazada = $proveedor->fresh('calificacionesCampos')->estadoGeneralCalificacionFicha() === 'Rechazado';

        $documentosRechazados = DocumentoProveedor::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->where('Estado_Calificacion', 'Rechazado')
            ->with('tipoDocumento')
            ->get();

        // "Le falta un producto aprobado" solo cuenta como motivo de
        // rechazo si a este proveedor le corresponden productos -> a uno
        // de puros servicios no se le puede reprochar no tenerlos.
        $leFaltanProductos = $diagnostico['requiere_productos'] && ! $diagnostico['hay_producto_aprobado'];

        // Ninguna de las 3 condiciones de rechazo explícito se cumple
        // (lo más probable: la ficha o la documentación todavía no
        // terminan de calificarse en algún flujo distinto al normal) ->
        // no corresponde tomar todavía una decisión final.
        if (! $fichaRechazada && $documentosRechazados->isEmpty() && ! $leFaltanProductos) {
            return;
        }

        $camposRechazados = $proveedor->calificacionesCampos->where('Estado', 'Rechazado')->values();

        $productosRechazados = Producto::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->where('Estado_Calificacion', 'Rechazado')
            ->get(['Nombre_Producto', 'Comentario_Calificacion']);

        app(ProveedorService::class)->cambiarEstado(
            $proveedor,
            EstadoProveedor::RECHAZADO,
            'Rechazo automático al cerrar la calificación de productos: ficha, documentación o productos con observaciones sin resolver.',
            $admin->Id_Usuario
        );

        $this->notificarProveedorRechazado($proveedor, $camposRechazados, $documentosRechazados, $productosRechazados);
    }

    /**
     * Avisa al proveedor, en el momento, que Calidad le rechazó un
     * documento y por qué (14-dic-2026). Antes el único aviso de rechazo
     * salía al registrar la calificación de productos, que casi nunca se
     * registra: ningún proveedor se enteraba de que tenía algo que
     * corregir. El correo final de "postulación rechazada" sigue igual.
     *
     * Un fallo al encolar el correo no debe deshacer la calificación ya
     * guardada: se registra en el log y se sigue.
     */
    protected function avisarDocumentoRechazado(DocumentoProveedor $documento): void
    {
        $proveedor = $documento->proveedor;

        if (! $proveedor?->Email) {
            return;
        }

        try {
            $empresa = $proveedor->empresa;

            (new AnonymousNotifiable())
                ->route('mail', $proveedor->Email)
                ->notify(new DocumentoRechazadoNotification(
                    $proveedor->Email,
                    $documento->tipoDocumento->Nombre_Documento ?? 'Documento',
                    $documento->Comentario_Calificacion,
                    $proveedor->nombreVisible(),
                    $empresa?->Nombre_Comercial ?? $empresa?->Razon_Social ?? 'Hanaska',
                ));
        } catch (\Throwable $e) {
            Log::warning('No se pudo encolar el aviso de documento rechazado', [
                'id_documento_proveedor' => $documento->Id_Documento_Proveedor,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function notificarProveedorAprobado(Proveedor $proveedor): void
    {
        if (! $proveedor->Email) {
            return;
        }

        $nombreEmpresa = $proveedor->empresa?->Nombre_Comercial ?? $proveedor->empresa?->Razon_Social ?? 'Hanaska';
        $nombreProveedor = $proveedor->nombreVisible();

        (new AnonymousNotifiable())
            ->route('mail', $proveedor->Email)
            ->notify(new ProveedorAprobadoNotification($proveedor->Email, $nombreProveedor, $nombreEmpresa));
    }

    /**
     * @param  \Illuminate\Support\Collection<int, CalificacionCampoFicha>  $camposRechazados
     * @param  \Illuminate\Database\Eloquent\Collection<int, DocumentoProveedor>  $documentosRechazados
     * @param  \Illuminate\Database\Eloquent\Collection<int, Producto>  $productosRechazados
     */
    protected function notificarProveedorRechazado(
        Proveedor $proveedor,
        $camposRechazados,
        $documentosRechazados,
        $productosRechazados
    ): void {
        if (! $proveedor->Email) {
            return;
        }

        $nombreEmpresa = $proveedor->empresa?->Nombre_Comercial ?? $proveedor->empresa?->Razon_Social ?? 'Hanaska';
        $nombreProveedor = $proveedor->nombreVisible();

        $campos = $camposRechazados->map(fn (CalificacionCampoFicha $c) => [
            'nombre' => self::ETIQUETAS_CAMPOS_FICHA[$c->Nombre_Campo] ?? $c->Nombre_Campo,
            'motivo' => $c->Comentario,
        ])->all();

        $documentos = $documentosRechazados->map(fn (DocumentoProveedor $d) => [
            'nombre' => $d->tipoDocumento->Nombre_Documento ?? 'Documento',
            'motivo' => $d->Comentario_Calificacion,
        ])->all();

        $productos = $productosRechazados->map(fn (Producto $p) => [
            'nombre' => $p->Nombre_Producto,
            'motivo' => $p->Comentario_Calificacion,
        ])->all();

        (new AnonymousNotifiable())
            ->route('mail', $proveedor->Email)
            ->notify(new ProveedorRechazadoNotification($proveedor->Email, $nombreProveedor, $nombreEmpresa, $campos, $documentos, $productos));
    }

    protected function proveedorDeLaEmpresa(int $idEmpresaActiva, int $idProveedor): Proveedor
    {
        return Proveedor::where('Id_Empresa', $idEmpresaActiva)
            ->where('Activo', 1)
            ->findOrFail($idProveedor);
    }

    /**
     * ¿Le queda algún documento ya vencido? Se mira la fecha de hoy y no
     * los 15 días de gracia de la suspensión: para VOLVER a estar
     * aprobado no alcanza con estar dentro del plazo de gracia, hay que
     * estar al día.
     */
    protected function tieneDocumentosVencidos(Proveedor $proveedor): bool
    {
        return DocumentoProveedor::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->whereNotNull('Fecha_Caducidad')
            ->whereDate('Fecha_Caducidad', '<', now()->toDateString())
            ->exists();
    }

    /**
     * Quién califica a un proveedor: ficha, documentos y productos.
     *
     * EL PROCESO ES DE CALIDAD (14-oct-2026, pedido explícito del usuario:
     * "ellos en realidad son los que deben calificar ficha y documentos,
     * admin y sistemas son apoyo, pero el proceso pertenece a Calidad
     * completamente"). Hasta ese día Calidad solo resolvía los productos
     * que le pasaba Compras, y la ficha y los documentos eran de
     * Admin/Sistemas; ahora los tres roles pueden con las tres partes.
     *
     * Se resuelve el rol desde el pivote Usuario_Empresa de la empresa
     * activa (no desde un campo fijo del usuario), porque el mismo usuario
     * puede tener roles distintos en distintas empresas.
     *
     * Lo que NO cambia: el paso de Compras en productos. Calidad sigue sin
     * poder aprobar un producto que Compras todavía no miró (ver
     * calificarProducto); eso lo cuida la etapa del producto, no el rol.
     */
    protected function verificarPuedeCalificar(Usuario $usuario, int $idEmpresaActiva): void
    {
        if ($usuario->Tipo_Usuario !== 'Interno') {
            throw new AccessDeniedHttpException('Solo usuarios internos pueden calificar proveedores.');
        }

        $puede = $usuario->esCalidad($idEmpresaActiva)
            || $usuario->esAdmin($idEmpresaActiva)
            || $usuario->esSistemas($idEmpresaActiva);

        if (! $puede) {
            throw new AccessDeniedHttpException('Solo los roles Calidad, Admin y Sistemas pueden calificar proveedores.');
        }
    }

    /**
     * La FICHA (no los documentos ni los productos) la califica también
     * Compras, desde el 16-oct-2026 (pedido explícito del usuario): ve y
     * aprueba o rechaza la ficha de cualquier proveedor de la empresa. La
     * califica el primero que llegue, Compras o Calidad.
     *
     * Por eso es un permiso aparte de verificarPuedeCalificar: los
     * documentos y los productos siguen siendo de Calidad (con Admin y
     * Sistemas de apoyo).
     */
    public function verificarPuedeCalificarFicha(Usuario $usuario, int $idEmpresaActiva): void
    {
        if ($usuario->Tipo_Usuario === 'Interno' && $usuario->esCompras($idEmpresaActiva)) {
            return;
        }

        $this->verificarPuedeCalificar($usuario, $idEmpresaActiva);
    }
}
