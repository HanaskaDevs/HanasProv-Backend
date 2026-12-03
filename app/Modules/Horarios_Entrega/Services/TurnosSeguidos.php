<?php

namespace App\Modules\Horarios_Entrega\Services;

use App\Modules\Horarios_Entrega\Models\HorarioEntregaProveedor;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * TURNOS SEGUIDOS (03-dic-2026, pedido del usuario).
 *
 * Si un proveedor tiene el mismo día dos turnos seguidos (por ejemplo 9:30 y
 * 10:30), es el mismo camión que llega una sola vez, así que los turnos se
 * tratan como UN bloque:
 *
 *  - Llega a la hora del primero (9:30) o antes: A tiempo en todos.
 *  - Llega después del primero pero antes de que pase la tolerancia del
 *    ÚLTIMO (10:31 a 10:59 con 30 min, y también 9:31 a 10:30): Atrasado en
 *    todos. Se puede marcar el arribo directo.
 *  - 30 min o más después del último (11:00): Rechazado en todos, y el
 *    Guardia pide aprobación como siempre.
 *  - El Guardia marca el arribo UNA vez y queda en todos los turnos del
 *    bloque; lo mismo cuando Calidad aprueba una solicitud.
 *
 * Turnos separados (9:30 y 15:30) siguen yendo cada uno por su lado.
 *
 * QUÉ ES "SEGUIDO" (decisiones del usuario, 03-dic-2026):
 *  - Mismo proveedor, misma empresa, mismo día.
 *  - La hora de llegada del siguiente está a config('portal.
 *    minutos_turnos_seguidos') minutos o menos (60) de la del anterior, sin
 *    importar cuánto dura el primero. Se encadena: 9:00, 9:45 y 10:30 son un
 *    solo bloque aunque entre 9:00 y 10:30 haya 90 min.
 *  - Sin importar clasificación ni andén (casi siempre son Perecibles y No
 *    perecibles del mismo proveedor).
 *  - Los pedidos fuera de planificación NO se juntan: tienen su propia
 *    tolerancia (10 min, sin aprobación) y van siempre solos.
 */
class TurnosSeguidos
{
    /** Minutos máximos entre la llegada de un turno y la del siguiente para que sean un bloque. */
    public static function minutosEntreLlegadas(): int
    {
        return (int) config('portal.minutos_turnos_seguidos', 60);
    }

    /**
     * Agrupa citas de UN mismo día en bloques.
     *
     * @param  Collection<int, HorarioEntregaProveedor>  $horarios
     * @return array<int, array{ids: array<int, int>, inicio: string, ultimo: string, horas: array<int, string>}>
     *         por Id_Horario_Entrega_Proveedor: los ids del bloque (él incluido),
     *         la hora del primero y la del último ('HH:MM') y todas las horas.
     *         Un turno solo es un bloque de uno (inicio = ultimo).
     */
    public static function agrupar(Collection $horarios): array
    {
        $resultado = [];

        $grupos = $horarios->groupBy(fn (HorarioEntregaProveedor $h) => $h->esFueraDePlanificacion()
            ? 'fp-' . $h->Id_Horario_Entrega_Proveedor
            : $h->Id_Empresa . '-' . $h->Id_Proveedor);

        foreach ($grupos as $delProveedor) {
            $ordenados = $delProveedor->sortBy(fn (HorarioEntregaProveedor $h) => self::minutosDelDia($h->Hora_Llegada))->values();

            $bloque = [];
            $anterior = null;

            foreach ($ordenados as $h) {
                $minutos = self::minutosDelDia($h->Hora_Llegada);

                if ($anterior !== null && $minutos - $anterior > self::minutosEntreLlegadas()) {
                    self::cerrar($bloque, $resultado);
                    $bloque = [];
                }

                $bloque[] = $h;
                $anterior = $minutos;
            }

            self::cerrar($bloque, $resultado);
        }

        return $resultado;
    }

    /**
     * Los bloques de las citas de esos proveedores en esa fecha, mirando
     * TODAS sus citas activas del día (no solo las que se están mostrando:
     * la pantalla filtra por clasificación y el turno hermano puede ser de
     * otra).
     *
     * @param  iterable<int, mixed>  $idsProveedor
     * @return array<int, array{ids: array<int, int>, inicio: string, ultimo: string, horas: array<int, string>}>
     */
    public static function delDia(int $idEmpresa, CarbonInterface $dia, iterable $idsProveedor): array
    {
        $ids = collect($idsProveedor)->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $horarios = $ids->chunk(1000)->flatMap(fn (Collection $tanda) => HorarioEntregaProveedor::where('Id_Empresa', $idEmpresa)
            ->where('Activo', 1)
            ->planificados()
            ->queTocanEl($dia)
            ->whereIn('Id_Proveedor', $tanda->all())
            ->get());

        return self::agrupar($horarios);
    }

    /** El bloque de UNA cita en esa fecha (él solo si no tiene turnos seguidos). */
    public static function bloqueDe(HorarioEntregaProveedor $horario, CarbonInterface $dia): array
    {
        if ($horario->esFueraDePlanificacion()) {
            return self::solo($horario);
        }

        return self::delDia((int) $horario->Id_Empresa, $dia, [$horario->Id_Proveedor])[$horario->Id_Horario_Entrega_Proveedor]
            ?? self::solo($horario);
    }

    /** Bloque de un solo turno. */
    public static function solo(HorarioEntregaProveedor $horario): array
    {
        $hora = self::hhmm($horario->Hora_Llegada);

        return ['ids' => [(int) $horario->Id_Horario_Entrega_Proveedor], 'inicio' => $hora, 'ultimo' => $hora, 'horas' => [$hora]];
    }

    /** @param  array<int, HorarioEntregaProveedor>  $bloque */
    private static function cerrar(array $bloque, array &$resultado): void
    {
        if ($bloque === []) {
            return;
        }

        $horas = array_map(fn (HorarioEntregaProveedor $h) => self::hhmm($h->Hora_Llegada), $bloque);
        $datos = [
            'ids' => array_map(fn (HorarioEntregaProveedor $h) => (int) $h->Id_Horario_Entrega_Proveedor, $bloque),
            'inicio' => $horas[0],
            'ultimo' => $horas[count($horas) - 1],
            'horas' => array_values(array_unique($horas)),
        ];

        foreach ($datos['ids'] as $id) {
            $resultado[$id] = $datos;
        }
    }

    private static function minutosDelDia(mixed $hora): int
    {
        [$h, $m] = array_pad(explode(':', trim((string) $hora)), 2, '0');

        return (int) $h * 60 + (int) $m;
    }

    /** '09:30:00' / '09:30:00.0000000' -> '09:30'. */
    private static function hhmm(mixed $hora): string
    {
        return substr(trim((string) $hora), 0, 5);
    }
}
