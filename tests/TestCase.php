<?php

namespace Tests;

use App\Models\Empresa;
use App\Models\Rol;
use App\Modules\Auth\Models\Sesion;
use App\Modules\Auth\Models\Usuario;
use App\Modules\Auth\Models\UsuarioEmpresa;
use App\Modules\Documentos_Proveedor\Models\Archivo;
use App\Modules\Documentos_Proveedor\Models\DocumentoProveedor;
use App\Modules\Documentos_Proveedor\Services\DocumentoProveedorService;
use App\Modules\Ficha_Productos\Models\Producto;
use App\Modules\Ficha_Productos\Models\UnidadPresentacion;
use App\Modules\Horarios_Entrega\Models\HorarioEntregaProveedor;
use App\Modules\Pedidos\Models\PedidoCompra;
use App\Modules\Proveedores\Models\CalificacionCampoFicha;
use App\Modules\Proveedores\Models\EstadoProveedor;
use App\Modules\Proveedores\Models\Proveedor;
use App\Modules\Proveedores\Services\CalificacionProveedorService;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Base de todos los tests.
 *
 * ¡OJO CON EL AISLAMIENTO! Se usa DatabaseTransactions, NO RefreshDatabase.
 * Los tests corren contra la MISMA base de datos del .env (la de pruebas),
 * que tiene datos reales cargados a mano y el esquema ya migrado:
 *
 *  - DatabaseTransactions abre una transacción antes de cada test y hace
 *    rollback al terminar -> lo que el test escribe desaparece, y lo que ya
 *    estaba sigue ahí intacto.
 *  - RefreshDatabase, en cambio, hace `migrate:fresh`: BORRA todas las
 *    tablas y las vuelve a crear. Apuntado a esta base, la primera corrida
 *    se lleva puestos los proveedores, usuarios y documentos existentes.
 *
 * Por eso ningún test debería usar RefreshDatabase mientras la base de
 * pruebas sea compartida con datos que a alguien le importan. Si algún día
 * hace falta correr las migraciones desde cero, eso va contra una base
 * aparte y descartable, no contra esta.
 *
 * Consecuencia práctica del rollback: los catálogos que el sistema NO
 * permite editar por interfaz (Rol, Estado_Proveedor, Tipo_Documento...) se
 * dan por existentes y se leen de la base, no se crean por test. Eso es
 * justamente lo que garantiza el RolEstadoProveedorSeeder.
 */
abstract class TestCase extends BaseTestCase
{
    use DatabaseTransactions;

    /**
     * Id de un Rol por nombre. Si falta, el mensaje apunta directo al
     * seeder en vez de reventar más adelante con un error de foreign key
     * que no dice nada.
     */
    protected function idRol(string $nombreRol): int
    {
        $idRol = Rol::where('Nombre_Rol', $nombreRol)->value('Id_Rol');

        $this->assertNotNull(
            $idRol,
            "No existe el rol '{$nombreRol}' en la base de pruebas. Corré: php artisan db:seed --class=RolEstadoProveedorSeeder"
        );

        return (int) $idRol;
    }

    /** RUC de 13 dígitos único, para no chocar con los que ya existen. */
    protected function rucFalso(): string
    {
        return (string) random_int(1000000000000, 9999999999999);
    }

    protected function crearEmpresa(array $extra = []): Empresa
    {
        return Empresa::create([
            'Razon_Social' => 'Empresa Test '.Str::random(6),
            'Ruc' => $this->rucFalso(),
            'Nombre_Comercial' => 'Test',
            // Empresa_BC hace falta para cualquier cosa que consulte las
            // tablas espejo BC_* (pedidos por bodega, fill rate): sin él,
            // PedidoInternoService lanza "Esta empresa no tiene configurado
            // el código Empresa_BC" y el test falla por el setup, no por lo
            // que estaba probando.
            'Empresa_BC' => 'test',
            'Activo' => true,
            'Fecha_Creacion' => now(),
            ...$extra,
        ]);
    }

    /**
     * Usuario interno (staff) con un rol dado DENTRO de esa empresa -> el
     * rol nunca es un campo del usuario, siempre vive en el pivote
     * Usuario_Empresa (el mismo usuario puede tener roles distintos en
     * empresas distintas).
     */
    protected function crearUsuarioInterno(Empresa $empresa, string $rol = 'Sistemas', array $extra = []): Usuario
    {
        $usuario = Usuario::create([
            'Email' => 'interno_'.Str::lower(Str::random(10)).'@test.local',
            'Password_Hash' => Hash::make('secreto123'),
            'Nombre_Completo' => 'Interno de Prueba',
            'Cargo' => 'QA',
            'Tipo_Usuario' => 'Interno',
            'Requiere_Cambio_Password' => false,
            'Activo' => true,
            'Fecha_Creacion' => now(),
            ...$extra,
        ]);

        UsuarioEmpresa::create([
            'Id_Usuario' => $usuario->Id_Usuario,
            'Id_Empresa' => $empresa->Id_Empresa,
            'Id_Rol' => $this->idRol($rol),
            'Activo' => true,
            'Fecha_Creacion' => now(),
        ]);

        return $usuario->fresh();
    }

    /**
     * Usuario externo + su Proveedor en esa empresa, ya vinculados por
     * Usuario_Proveedor (así queda igual que después de activar la cuenta).
     *
     * @return array{0: Usuario, 1: Proveedor}
     */
    /**
     * Deja al proveedor con entrega esa fecha (hoy si no se indica): el día
     * en el calendario de horarios y un pedido con recepción esperada ese
     * día. Desde el 26-oct-2026 hacen falta LAS DOS para calificar una
     * recepción o empezar una auditoría; con $calendario / $pedido en false
     * se arma el caso en que falta una.
     */
    protected function crearEntrega(
        Empresa $empresa,
        Proveedor $proveedor,
        ?CarbonInterface $fecha = null,
        string $horaLlegada = '07:00',
        bool $calendario = true,
        bool $pedido = true,
        bool $habilitado = true
    ): void {
        $fecha = $fecha ? $fecha->copy()->startOfDay() : now()->startOfDay();

        // Las recepciones solo se califican a proveedores con ficha y un
        // producto aprobados: la entrega de prueba los deja así salvo que
        // el test diga lo contrario.
        if ($habilitado) {
            $this->habilitarParaRecepcion($proveedor);
        }
        $dias = [0 => 'Domingo', 1 => 'Lunes', 2 => 'Martes', 3 => 'Miercoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sabado'];

        if ($calendario) {
            HorarioEntregaProveedor::create([
                'Id_Empresa' => $empresa->Id_Empresa,
                'Id_Proveedor' => $proveedor->Id_Proveedor,
                'Clasificacion' => 'Fruver',
                'Dia_Entrega' => $dias[$fecha->dayOfWeek],
                'Hora_Llegada' => $horaLlegada,
                'Activo' => 1,
                'Fecha_Creacion' => now(),
            ]);
        }

        if ($pedido) {
            PedidoCompra::create([
                'Id_Empresa' => $empresa->Id_Empresa,
                'Id_Proveedor' => $proveedor->Id_Proveedor,
                'Nro_Pedido' => 'TEST-'.random_int(100000, 999999),
                'Fecha_Registro_BC' => $fecha->copy()->subDays(5)->toDateString(),
                'Fecha_Recepcion_Esperada' => $fecha->toDateString(),
                'Fecha_Sincronizacion' => now(),
                'Activo' => 1,
                'Estado' => 'Abierto',
            ]);
        }
    }

    /**
     * Deja al proveedor habilitado para calificar recepciones: todos los
     * campos de la ficha aprobados y un producto aprobado (ver
     * AgendaRecepcionService::idsHabilitadosParaRecepcion). Idempotente.
     */
    protected function habilitarParaRecepcion(Proveedor $proveedor, bool $ficha = true, bool $producto = true): void
    {
        if ($ficha && ! CalificacionCampoFicha::where('Id_Proveedor', $proveedor->Id_Proveedor)->exists()) {
            $campos = [
                ...CalificacionProveedorService::CAMPOS_SECCION1,
                CalificacionProveedorService::CAMPO_CLASE,
                CalificacionProveedorService::CAMPO_CATEGORIA,
            ];
            // Calificado_Por no tiene foreign key: basta un usuario cualquiera.
            $calificador = (int) Usuario::value('Id_Usuario');

            foreach ($campos as $campo) {
                CalificacionCampoFicha::create([
                    'Id_Proveedor' => $proveedor->Id_Proveedor,
                    'Nombre_Campo' => $campo,
                    'Estado' => 'Aprobado',
                    'Calificado_Por' => $calificador,
                    'Fecha_Calificacion' => now(),
                ]);
            }
        }

        if ($producto && ! Producto::where('Id_Proveedor', $proveedor->Id_Proveedor)->where('Estado_Calificacion', 'Aprobado')->exists()) {
            Producto::create([
                'Id_Proveedor' => $proveedor->Id_Proveedor,
                'Id_Unidad_Presentacion' => (int) UnidadPresentacion::where('Activo', 1)->value('Id_Unidad_Presentacion'),
                'Nombre_Producto' => 'PRODUCTO APROBADO DE PRUEBA',
                'Activo' => 1,
                'Bloqueado' => 0,
                'Estado_Calificacion' => 'Aprobado',
                'Fecha_Creacion' => now(),
            ]);
        }
    }

    /**
     * Carga YA APROBADOS los documentos obligatorios que le tocan al
     * proveedor y que todavía no tiene (28-dic-2026): desde entonces la
     * aprobación automática exige todos los obligatorios, no solo que lo
     * cargado esté aprobado. Las pruebas que miran otra condición (ficha,
     * producto, un documento vencido) lo usan para dejar esta en verde.
     * $exceptoIdsTipo deja afuera los tipos que la prueba maneja a mano.
     */
    protected function cargarObligatoriosAprobados(Proveedor $proveedor, array $exceptoIdsTipo = []): void
    {
        $idUsuario = (int) Usuario::value('Id_Usuario');
        $yaCargados = DocumentoProveedor::where('Id_Proveedor', $proveedor->Id_Proveedor)
            ->where('Activo', 1)
            ->pluck('Id_Tipo_Documento')
            ->all();

        foreach (app(DocumentoProveedorService::class)->tiposObligatoriosAplicables($proveedor->fresh()) as $tipo) {
            if (in_array($tipo->Id_Tipo_Documento, [...$yaCargados, ...$exceptoIdsTipo])) {
                continue;
            }

            $archivo = Archivo::create([
                'Id_Proveedor' => $proveedor->Id_Proveedor,
                'Nombre_Original' => 'obligatorio.pdf',
                'Ruta_Almacenamiento' => 'tests/obligatorio.pdf',
                'Hash_Archivo' => hash('sha256', 'obligatorio'.$tipo->Id_Tipo_Documento),
                'Tipo_Mime' => 'application/pdf',
                'Tamano_Bytes' => 1024,
                'Categoria_Archivo' => 'test',
                'Id_Usuario_Carga' => $idUsuario,
                'Fecha_Carga' => now(),
                'Activo' => 1,
            ]);

            DocumentoProveedor::create([
                'Id_Proveedor' => $proveedor->Id_Proveedor,
                'Id_Tipo_Documento' => $tipo->Id_Tipo_Documento,
                'Id_Archivo' => $archivo->Id_Archivo,
                'Fecha_Caducidad' => $tipo->Requiere_Fecha_Caducidad ? now()->addYear()->toDateString() : null,
                'Estado' => 'Vigente',
                'Activo' => 1,
                'Estado_Calificacion' => 'Aprobado',
                'Calificado_Por' => $idUsuario,
                'Fecha_Calificacion' => now(),
                'Fecha_Creacion' => now(),
            ]);
        }
    }

    protected function crearProveedorConUsuario(Empresa $empresa, array $extraProveedor = []): array
    {
        $email = 'prov_'.Str::lower(Str::random(10)).'@test.local';

        $usuario = Usuario::create([
            'Email' => $email,
            'Password_Hash' => Hash::make('secreto123'),
            'Nombre_Completo' => 'Proveedor de Prueba',
            'Tipo_Usuario' => 'Proveedor',
            'Requiere_Cambio_Password' => false,
            'Activo' => true,
            'Fecha_Creacion' => now(),
        ]);

        UsuarioEmpresa::create([
            'Id_Usuario' => $usuario->Id_Usuario,
            'Id_Empresa' => $empresa->Id_Empresa,
            'Id_Rol' => $this->idRol('Proveedor'),
            'Activo' => true,
            'Fecha_Creacion' => now(),
        ]);

        $proveedor = Proveedor::create([
            'Id_Empresa' => $empresa->Id_Empresa,
            'Id_Estado_Proveedor' => EstadoProveedor::ASPIRANTE,
            'Ruc' => $this->rucFalso(),
            'Razon_Social' => 'Proveedor Test '.Str::random(6),
            'Email' => $email,
            'Seccion_Actual' => 1,
            'Porcentaje_Completado_Ficha' => 0,
            'Fecha_Postulacion' => now(),
            'Activo' => true,
            'Fecha_Creacion' => now(),
            ...$extraProveedor,
        ]);

        $usuario->proveedores()->attach($proveedor->Id_Proveedor, [
            'Activo' => true,
            'Fecha_Creacion' => now()->format('Y-m-d\TH:i:s'),
        ]);

        return [$usuario->fresh(), $proveedor->fresh()];
    }

    /**
     * Cabeceras para pegarle a la API como este usuario, replicando lo que
     * hace AuthService::login: token de Sanctum + su fila en Sesion (el
     * middleware EmpresaActiva rechaza con 401 si no encuentra una sesión
     * activa para ese token) + el header X-Empresa-Activa que manda el
     * front en cada petición.
     *
     * @return array<string, string>
     */
    protected function cabecerasComo(Usuario $usuario, ?Empresa $empresa = null): array
    {
        /*
         * El guard de Sanctum CACHEA el usuario que resolvió. En un test
         * que pega varias veces a la API con usuarios distintos (ej. el
         * proveedor carga su ficha y después un interno la califica), la
         * aplicación es la misma entre peticiones, así que la segunda
         * seguiría viéndose como el PRIMER usuario por más que se manden
         * las cabeceras correctas -> aparecían 403 fantasma que no pasan
         * en producción, donde cada petición arranca con una aplicación
         * nueva. Se olvidan los guards para forzar que vuelva a resolver.
         */
        $this->app['auth']->forgetGuards();

        $tokenResult = $usuario->createToken('test');

        Sesion::create([
            'Id_Usuario' => $usuario->Id_Usuario,
            'Token' => (string) $tokenResult->accessToken->id,
            'Fecha_Inicio' => now(),
            'Fecha_Expiracion' => now()->addHours(12),
            'Activa' => true,
            'Id_Empresa_Activa' => $empresa?->Id_Empresa,
        ]);

        return array_filter([
            'Authorization' => 'Bearer '.$tokenResult->plainTextToken,
            'Accept' => 'application/json',
            'X-Empresa-Activa' => $empresa ? (string) $empresa->Id_Empresa : null,
        ]);
    }
}
