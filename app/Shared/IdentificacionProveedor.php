<?php

namespace App\Shared;

use Closure;

/**
 * Identificación del proveedor: RUC (nacional) o número de identificación
 * de su país (internacional). Regla única para todos los formularios que
 * piden el "RUC" (activar cuenta, ficha, alta de proveedor).
 *
 * NACIONAL (lo de siempre, sin cambios): exactamente 13 dígitos.
 *
 * INTERNACIONAL (04-dic-2026, pedido del usuario): los proveedores de
 * importaciones no tienen RUC ecuatoriano. Su identificación puede llevar
 * letras y tener otro largo (Brasil CNPJ 14, China USCC 18, EE. UU. EIN 9,
 * Perú RUC 11...). Se acepta de 5 a 50 caracteres (eran 20 hasta el
 * 08-dic-2026, el usuario pidió subirlo), letras y números, con
 * guiones intermedios opcionales. Se guarda en MAYÚSCULAS y sin espacios,
 * para que "ab-123" y "AB-123" no queden como dos proveedores distintos
 * (el índice único UQ_Proveedor_Empresa_Ruc compara con la collation CI,
 * pero así el dato además se ve igual en todas partes).
 *
 * Que sea internacional lo marca el propio proveedor con una casilla
 * (Proveedor.Es_Internacional). Sin la casilla, todo sigue como antes.
 *
 * Espejo del frontend: src/shared/utils/identificacionProveedor.ts. Si se
 * cambia una regla acá, cambiarla allá también.
 */
class IdentificacionProveedor
{
    public const LARGO_NACIONAL = 13;

    public const LARGO_MINIMO_INTERNACIONAL = 5;

    /**
     * Tamaño de la columna Proveedor.Ruc: VARCHAR(50) desde el 08-dic-2026
     * (migración 2026_12_08_100000_identificacion_internacional_50; antes 20).
     */
    public const LARGO_MAXIMO_INTERNACIONAL = 50;

    private const PATRON_NACIONAL = '/^\d{13}$/';

    private const PATRON_INTERNACIONAL = '/^[A-Z0-9](?:[A-Z0-9-]*[A-Z0-9])?$/';

    /**
     * Deja la identificación como se guarda: sin espacios y, si es
     * internacional, en mayúsculas. La nacional solo se recorta.
     */
    public static function normalizar(?string $valor, bool $internacional): ?string
    {
        if ($valor === null) {
            return null;
        }

        $limpio = preg_replace('/\s+/u', '', $valor);

        return $internacional ? mb_strtoupper($limpio) : $limpio;
    }

    /** ¿Cumple el formato que le toca? Recibe el valor ya normalizado. */
    public static function esValida(?string $valor, bool $internacional): bool
    {
        if ($valor === null || $valor === '') {
            return false;
        }

        if (! $internacional) {
            return preg_match(self::PATRON_NACIONAL, $valor) === 1;
        }

        $largo = strlen($valor);

        return $largo >= self::LARGO_MINIMO_INTERNACIONAL
            && $largo <= self::LARGO_MAXIMO_INTERNACIONAL
            && preg_match(self::PATRON_INTERNACIONAL, $valor) === 1;
    }

    /** Mensaje para el usuario, según el tipo. */
    public static function mensaje(bool $internacional): string
    {
        return $internacional
            // Sin el tope máximo a la vista (decisión del usuario, 08-dic-2026).
            ? 'El número de identificación debe tener al menos '.self::LARGO_MINIMO_INTERNACIONAL.' caracteres, solo letras, números y guiones.'
            : 'El RUC debe tener exactamente 13 dígitos, solo números.';
    }

    /**
     * Regla de validación de Laravel para el campo 'ruc'. Mira la casilla
     * 'es_internacional' del mismo formulario para saber qué formato exigir.
     *
     * @param  Closure(): bool  $esInternacional
     */
    public static function regla(Closure $esInternacional): Closure
    {
        return function (string $atributo, mixed $valor, Closure $fallar) use ($esInternacional) {
            $internacional = $esInternacional();

            if (! is_string($valor) || ! self::esValida(self::normalizar($valor, $internacional), $internacional)) {
                $fallar(self::mensaje($internacional));
            }
        };
    }
}
