<?php

namespace App\Modules\Auth\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shape para el panel de administración de usuarios externos (Proveedores).
 * Antes de que completen la Ficha de Proveedor, "proveedor" viene null.
 */
class UsuarioExternoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $vinculoEmpresa = $this->usuarioEmpresas->first();
        $proveedor = $this->proveedores->first();

        return [
            'id' => $this->Id_Usuario,
            'email' => $this->Email,
            'nombre_completo' => $this->Nombre_Completo,
            'activo' => (bool) $this->Activo,
            // Distinto de 'activo': una cuenta puede estar inactiva porque
            // un administrador la dio de baja, o bloqueada porque falló el
            // login 3 veces. La pantalla tiene que poder diferenciarlas.
            'bloqueado_por_intentos' => (bool) $this->Bloqueado_Por_Intentos,
            'fecha_bloqueo' => $this->Fecha_Bloqueo,
            'requiere_activacion' => (bool) $this->Requiere_Cambio_Password,
            'es_internacional' => (bool) $this->Es_Internacional,
            'ultimo_acceso' => $this->Ultimo_Acceso,
            'ficha_completada' => $proveedor !== null,
            'proveedor' => $proveedor ? [
                'id_proveedor' => $proveedor->Id_Proveedor,
                'razon_social' => $proveedor->Razon_Social,
                'porcentaje_completado_ficha' => $proveedor->Porcentaje_Completado_Ficha,
            ] : null,
            'rol' => $vinculoEmpresa ? [
                'id_rol' => $vinculoEmpresa->Id_Rol,
                'nombre_rol' => $vinculoEmpresa->rol->Nombre_Rol,
            ] : null,
            'fecha_creacion' => $this->Fecha_Creacion,
        ];
    }
}
