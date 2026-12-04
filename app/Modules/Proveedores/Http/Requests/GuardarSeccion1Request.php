<?php

namespace App\Modules\Proveedores\Http\Requests;

use App\Modules\Proveedores\Models\Proveedor;
use App\Shared\IdentificacionProveedor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Sección 1: Información del Proveedor (Datos Generales + Contactos).
 * Todo es obligatorio, con la única excepción de Página web.
 */
class GuardarSeccion1Request extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Mismo criterio que la activación: ver IdentificacionProveedor::normalizar. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('ruc'))) {
            $this->merge(['ruc' => IdentificacionProveedor::normalizar($this->input('ruc'), $this->esInternacional())]);
        }
    }

    /**
     * ¿Proveedor internacional? Lo dice la casilla del formulario; si no
     * viene (una app vieja que no la conoce), vale lo que ya está guardado,
     * para no exigirle un RUC de 13 dígitos a quien se registró como
     * internacional.
     */
    public function esInternacional(): bool
    {
        if ($this->has('es_internacional')) {
            return $this->boolean('es_internacional');
        }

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

    public function rules(): array
    {
        return [
            // Nacional: 13 dígitos. Internacional (04-dic-2026): letras y
            // números de 5 a 20 (App\Shared\IdentificacionProveedor).
            'es_internacional' => ['sometimes', 'boolean'],
            'ruc' => ['required', 'string', IdentificacionProveedor::regla(fn () => $this->esInternacional())],
            // Tiene que ser un Código real del catálogo de Grupos de
            // impuesto: es el valor que se postea a BC, y cualquier otra
            // cosa (texto libre, como era antes) haría que BC rechace el
            // registro del proveedor recién al final del proceso.
            'clase_contribuyente' => [
                'required',
                'string',
                Rule::exists('Grupo_Impuesto_BC', 'Codigo')->where('Activo', 1),
            ],
            'razon_social' => ['required', 'string', 'max:200'],
            // Opcional: si el proveedor no tiene nombre comercial se guarda
            // la razón social (ver Proveedor::booted).
            'nombre_comercial' => ['nullable', 'string', 'max:200'],
            'email' => ['required', 'email', 'max:150'],
            'telefono' => ['required', 'string', 'max:20'],
            'direccion' => ['required', 'string', 'max:300'],
            'ciudad' => ['required', 'string', 'max:50'],
            'pagina_web' => ['nullable', 'string', 'max:300'],
            'latitud' => ['required', 'numeric', 'between:-90,90'],
            'longitud' => ['required', 'numeric', 'between:-180,180'],

            'representante_legal' => ['required', 'string', 'max:100'],
            'correo_representante' => ['required', 'email', 'max:200'],
            'telefono_representante' => ['required', 'string', 'max:10'],

            'contacto_venta' => ['required', 'string', 'max:100'],
            'correo_venta' => ['required', 'email', 'max:200'],
            'telefono_contacto_venta' => ['required', 'string', 'max:10'],

            'contacto_calidad' => ['required', 'string', 'max:100'],
            'correo_calidad' => ['required', 'email', 'max:200'],
            'telefono_contacto_calidad' => ['required', 'string', 'max:10'],

            'contacto_contabilidad' => ['required', 'string', 'max:100'],
            'correo_contabilidad' => ['required', 'email', 'max:200'],
            'telefono_contabilidad' => ['required', 'string', 'max:200'],

            // Ver GuardarSeccion3Request: mismo mecanismo, por si esta es la
            // sección que completa la ficha (se llenan fuera de orden).
            'acepta_politicas' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            // El mensaje por defecto ("El campo clase contribuyente
            // seleccionado no es válido") no dice qué hacer -> pasa
            // sobre todo con una ficha vieja que traía texto libre.
            'clase_contribuyente.exists' => 'Selecciona una clase de contribuyente de la lista.',
        ];
    }
}