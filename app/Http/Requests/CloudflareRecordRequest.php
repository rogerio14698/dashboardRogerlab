<?php

namespace App\Http\Requests;

use App\Domain\Cloudflare\CloudflareClient;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Alta y edición de registros DNS: valida tipo, nombre, contenido, TTL y proxy antes de llamar a Cloudflare. */
class CloudflareRecordRequest extends FormRequest
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    private const HOST = '(?:[A-Za-z0-9_](?:[A-Za-z0-9_-]{0,61}[A-Za-z0-9_])?)(?:\.[A-Za-z0-9_](?:[A-Za-z0-9_-]{0,61}[A-Za-z0-9_])?)*';

    public function authorize(): bool
    {
        return $this->user()?->can('cloudflare.manage') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $type = (string) $this->input('type');

        return [
            'zone' => ['required', 'string', Rule::in(app(CloudflareClient::class)->allowedZones())],
            'type' => ['required', 'string', Rule::in(self::TYPES)],
            'name' => ['required', 'string', 'max:253', 'regex:/^(@|(?:\*\.)?'.self::HOST.')$/D'],
            'content' => ['required', 'string', 'max:2048', ...$this->contentRules($type)],
            'ttl' => ['required', 'integer', 'min:1', 'max:86400', fn ($attr, $value, $fail) => ((int) $value === 1 || (int) $value >= 60) ? null : $fail('El TTL debe ser 1 (automático) o de 60 a 86400 segundos.')],
            'proxied' => ['nullable', 'boolean'],
            'priority' => [$type === 'MX' ? 'required' : 'nullable', 'integer', 'min:0', 'max:65535'],
        ];
    }

    /** @return list<mixed> */
    private function contentRules(string $type): array
    {
        return match ($type) {
            'A' => ['ipv4'],
            'AAAA' => ['ipv6'],
            'CNAME', 'MX' => ['regex:/^'.self::HOST.'\.?$/D'],
            'TXT' => ['regex:/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+$/D'],
            default => [],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'zone.in' => 'La zona indicada no está autorizada.',
            'type.in' => 'Tipo de registro no permitido (A, AAAA, CNAME, MX o TXT).',
            'name.regex' => 'Nombre no válido: usa @, un nombre de host o un comodín (*.ejemplo).',
            'content.ipv4' => 'El contenido debe ser una dirección IPv4 válida.',
            'content.ipv6' => 'El contenido debe ser una dirección IPv6 válida.',
            'content.regex' => 'El contenido no es válido para este tipo de registro.',
            'priority.required' => 'Los registros MX necesitan prioridad.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->boolean('proxied') && ! in_array($this->input('type'), ['A', 'AAAA', 'CNAME'], true)) {
                $validator->errors()->add('proxied', 'Solo los registros A, AAAA y CNAME pueden pasar por el proxy de Cloudflare.');
            }

            if ($this->boolean('proxied') && (int) $this->input('ttl') !== 1) {
                $validator->errors()->add('ttl', 'Con el proxy de Cloudflare activo el TTL debe ser 1 (automático).');
            }
        });
    }

    /** @return array<string, mixed> Carga útil para Cloudflare, sin la zona. */
    public function payload(): array
    {
        $data = $this->validated();
        $payload = [
            'type' => $data['type'],
            'name' => $data['name'],
            'content' => $data['content'],
            'ttl' => (int) $data['ttl'],
        ];

        if (in_array($data['type'], ['A', 'AAAA', 'CNAME'], true)) {
            $payload['proxied'] = $this->boolean('proxied');
        }
        if ($data['type'] === 'MX') {
            $payload['priority'] = (int) $data['priority'];
        }

        return $payload;
    }
}
