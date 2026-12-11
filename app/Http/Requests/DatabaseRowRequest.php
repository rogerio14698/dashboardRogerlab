<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Valida la forma de las operaciones sobre filas. La autorización (`database.manage`) se aplica en la ruta;
 * la existencia de base, tabla y columnas se comprueba contra el servidor en DatabaseController.
 */
class DatabaseRowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('database.manage') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'database' => ['required', 'string', 'max:64'],
            'table' => ['required', 'string', 'max:64'],
        ];

        if ($this->isMethod('POST') || $this->isMethod('PATCH') || $this->isMethod('PUT')) {
            $rules['values'] = ['required', 'array'];
            $rules['values.*'] = ['nullable', 'string'];
            $rules['nulls'] = ['nullable', 'array'];
            $rules['nulls.*'] = ['string', 'max:64'];
        }

        if (! $this->isMethod('POST')) {
            $rules['primary_value'] = ['required', 'string', 'max:255'];
        }

        return $rules;
    }
}
