<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/** Parámetros de navegación del explorador. Cualquier valor fuera de rango se rechaza con 422. */
class DatabaseBrowseRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 25;

    public const PER_PAGE_OPTIONS = [25, 50, 100];

    public const MAX_PAGE = 10000;

    public const MAX_SEARCH_LENGTH = 100;

    public function authorize(): bool
    {
        return $this->user()?->can('database.view') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'database' => ['nullable', 'string', 'max:64'],
            'table' => ['nullable', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:'.self::MAX_SEARCH_LENGTH],
            'page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PAGE],
            'per_page' => ['nullable', 'integer', 'in:'.implode(',', self::PER_PAGE_OPTIONS)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'search.max' => 'La búsqueda no puede superar '.self::MAX_SEARCH_LENGTH.' caracteres.',
            'search.string' => 'La búsqueda debe ser un texto.',
            'page.*' => 'La página debe ser un número entre 1 y '.self::MAX_PAGE.'.',
            'per_page.*' => 'El tamaño de página debe ser uno de: '.implode(', ', self::PER_PAGE_OPTIONS).'.',
            'database.*' => 'La base de datos indicada no es válida.',
            'table.*' => 'La tabla indicada no es válida.',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        abort(422, implode(' ', array_unique($validator->errors()->all())));
    }

    public function page(): int
    {
        return $this->integer('page', 1);
    }

    public function perPage(): int
    {
        return $this->integer('per_page', self::DEFAULT_PER_PAGE);
    }

    /** Término ya recortado, o null si no hay nada que buscar. */
    public function term(): ?string
    {
        $term = trim((string) $this->input('search', ''));

        return $term === '' ? null : $term;
    }
}
