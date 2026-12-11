<?php

namespace App\Http\Requests;

use App\Domain\Ovh\OvhVpsService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Foundation\Http\FormRequest;

class OvhRebootRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('ovh.manage') ?? false;
    }

    public function validationData(): array
    {
        return array_merge($this->all(), ['name' => $this->route('name')]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'regex:'.OvhVpsService::NAME_PATTERN],
            // Confirmación explícita: hay que escribir el nombre exacto del VPS.
            'confirm_name' => ['required', 'string', 'same:name'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.regex' => 'Nombre de servicio no válido.',
            'confirm_name.required' => 'Escribe el nombre del VPS para confirmar el reinicio.',
            'confirm_name.same' => 'El nombre escrito no coincide con el del VPS.',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(redirect()->route('ovh.index')->with('error', implode(' ', array_unique($validator->errors()->all()))));
    }
}
