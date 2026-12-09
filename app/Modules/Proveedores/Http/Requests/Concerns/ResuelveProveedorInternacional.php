<?php

namespace App\Modules\Proveedores\Http\Requests\Concerns;

use App\Modules\Proveedores\Models\Proveedor;

/**
 * ¿El proveedor de esta petición es internacional? Siempre lo GUARDADO
 * (Proveedor.Es_Internacional, que copia la marca que el personal interno
 * pone en la cuenta del usuario). Desde el 08-dic-2026 el formulario ya no
 * tiene casilla y un 'es_internacional' que venga en la petición se ignora:
 * un nacional no puede declararse extranjero desde su ficha.
 *
 * Compartido por GuardarSeccion1Request y GuardarContactosRequest
 * (09-dic-2026), porque las dos validan teléfonos según esta marca.
 */
trait ResuelveProveedorInternacional
{
    private ?bool $esInternacionalResuelto = null;

    public function esInternacional(): bool
    {
        return $this->esInternacionalResuelto ??= $this->resolverEsInternacional();
    }

    private function resolverEsInternacional(): bool
    {
        // Edición interna (Compras): el proveedor viene en la ruta.
        $idProveedor = $this->route('proveedor');
        if ($idProveedor !== null) {
            return (bool) Proveedor::whereKey((int) $idProveedor)->value('Es_Internacional');
        }

        // Mi Ficha: el del usuario en la empresa activa.
        $usuario = $this->user();
        $idEmpresa = (int) $this->attributes->get('id_empresa_activa');

        return $usuario !== null && $usuario->Tipo_Usuario === 'Proveedor' && (bool) $usuario->proveedores()
            ->where('Proveedor.Id_Empresa', $idEmpresa)
            ->value('Proveedor.Es_Internacional');
    }

    /**
     * Tope de dígitos de los teléfonos: 10 el nacional, 15 el internacional
     * (con código de país; máximo del estándar E.164). Mismo valor que
     * utils/telefono.ts del frontend.
     */
    protected function maximoTelefono(): int
    {
        return $this->esInternacional() ? 15 : 10;
    }
}
