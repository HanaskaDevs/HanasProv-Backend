<?php

namespace App\Modules\Proveedores\Http\Requests;

use App\Shared\IdentificacionProveedor;
use Illuminate\Foundation\Http\FormRequest;

class StoreProveedorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('ruc'))) {
            $this->merge(['ruc' => IdentificacionProveedor::normalizar($this->input('ruc'), $this->boolean('es_internacional'))]);
        }
    }

    public function rules(): array
    {
        return [
            // Misma regla que la activación y la ficha (04-dic-2026).
            'es_internacional' => ['sometimes', 'boolean'],
            'ruc' => ['required', 'string', IdentificacionProveedor::regla(fn () => $this->boolean('es_internacional'))],
            'razon_social' => ['required', 'string', 'max:200'],
            'email' => ['required', 'email', 'max:150'],
            // TODO: completar con el resto de campos de la Ficha de Proveedor
            // (secciones progresivas: clases, categorías, certificaciones, ubicación)
        ];
    }
}
