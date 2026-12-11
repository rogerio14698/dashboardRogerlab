<?php

namespace App\Domain\Cloudflare;

use App\Domain\Integrations\IntegrationException;
use App\Domain\Integrations\IntegrationHttp;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Cliente de la API v4 de Cloudflare para registros DNS. Solo opera sobre las zonas autorizadas en configuración,
 * con identificadores validados, y solo da por buena una operación cuando Cloudflare confirma `success: true`.
 * El token vive únicamente en el servidor.
 */
class CloudflareClient
{
    public const SERVICE = 'Cloudflare';

    public const ID_PATTERN = '/^[a-f0-9]{32}$/';

    private const BASE = 'https://api.cloudflare.com/client/v4';

    public function configured(): bool
    {
        return filled(config('services.cloudflare.api_token')) && $this->allowedZones() !== [];
    }

    /** @return list<string> */
    public function allowedZones(): array
    {
        $configured = (string) (config('services.cloudflare.allowed_zones') ?: config('services.cloudflare.zone_id'));

        return array_values(array_unique(array_filter(
            array_map('trim', explode(',', $configured)),
            fn (string $zone): bool => preg_match('/^[A-Za-z0-9]{6,64}$/', $zone) === 1,
        )));
    }

    public function isAllowedZone(string $zone): bool
    {
        return in_array($zone, $this->allowedZones(), true);
    }

    /**
     * @return array{records: list<array<string, mixed>>, page: int, total_pages: int, total_count: int}
     *
     * @throws IntegrationException
     */
    public function listRecords(string $zone, int $page = 1, int $perPage = 50): array
    {
        $response = $this->send('GET', $this->recordsPath($zone), ['page' => $page, 'per_page' => $perPage, 'order' => 'type', 'direction' => 'asc']);
        $result = $response->json('result');

        if (! is_array($result)) {
            throw new IntegrationException(self::SERVICE, 'Cloudflare ha devuelto una respuesta no válida.');
        }

        return [
            'records' => array_values(array_map([$this, 'normalize'], array_filter($result, 'is_array'))),
            'page' => (int) $response->json('result_info.page', $page),
            'total_pages' => max(1, (int) $response->json('result_info.total_pages', 1)),
            'total_count' => (int) $response->json('result_info.total_count', count($result)),
        ];
    }

    /** @return array<string, mixed> */
    public function getRecord(string $zone, string $id): array
    {
        return $this->singleRecord($this->send('GET', $this->recordsPath($zone).'/'.$this->id($id)));
    }

    /**
     * @param  array<string, mixed>  $payload  Datos ya validados.
     * @return array<string, mixed>
     */
    public function createRecord(string $zone, array $payload): array
    {
        return $this->singleRecord($this->send('POST', $this->recordsPath($zone), [], $payload));
    }

    /**
     * Actualización parcial (PATCH): solo se envían los campos modificados, así comentarios, etiquetas y ajustes
     * del registro no se sobrescriben.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function updateRecord(string $zone, string $id, array $changes): array
    {
        return $this->singleRecord($this->send('PATCH', $this->recordsPath($zone).'/'.$this->id($id), [], $changes));
    }

    /**
     * Nombre de dominio de la zona (requiere que el token tenga Zone · Read). Se cachea una hora.
     *
     * @throws IntegrationException
     */
    public function zoneName(string $zone): string
    {
        if (! $this->isAllowedZone($zone)) {
            throw new IntegrationException(self::SERVICE, 'La zona indicada no está autorizada.', 403);
        }

        $name = Cache::get('cloudflare.zone_name.'.$zone);

        if (! is_string($name)) {
            $name = strtolower((string) $this->send('GET', "/zones/{$zone}")->json('result.name'));

            if (! preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $name)) {
                throw new IntegrationException(self::SERVICE, 'No se ha podido comprobar el nombre de la zona (el token necesita el permiso Zone · Read).');
            }

            Cache::put('cloudflare.zone_name.'.$zone, $name, 3600);
        }

        return $name;
    }

    /**
     * El nombre debe ser `@`, el de la zona, un subdominio de ella o una etiqueta relativa sin puntos. Cloudflare
     * interpreta cualquier otro nombre como relativo a la zona, lo que crearía un registro distinto del esperado.
     *
     * @throws IntegrationException
     */
    public function assertNameInZone(string $zone, string $name): void
    {
        $zoneName = $this->zoneName($zone);
        $name = strtolower(rtrim($name, '.'));

        if ($name === '@' || $name === $zoneName || str_ends_with($name, '.'.$zoneName) || ! str_contains($name, '.')) {
            return;
        }

        throw new IntegrationException(self::SERVICE, "El nombre debe pertenecer a la zona {$zoneName}: usa el nombre completo o una etiqueta sin puntos.", 422);
    }

    public function deleteRecord(string $zone, string $id): void
    {
        $response = $this->send('DELETE', $this->recordsPath($zone).'/'.$this->id($id));

        if (data_get($response->json('result'), 'id') !== $id) {
            throw new IntegrationException(self::SERVICE, 'Cloudflare no ha confirmado la eliminación del registro.');
        }
    }

    /** @return array<string, mixed> */
    private function singleRecord(Response $response): array
    {
        $result = $response->json('result');

        if (! is_array($result) || ! isset($result['id'])) {
            throw new IntegrationException(self::SERVICE, 'Cloudflare no ha confirmado la operación.');
        }

        return $this->normalize($result);
    }

    /** @return array<string, mixed> Solo los campos que usa el panel. */
    private function normalize(array $record): array
    {
        return [
            'id' => (string) ($record['id'] ?? ''),
            'type' => (string) ($record['type'] ?? ''),
            'name' => (string) ($record['name'] ?? ''),
            'content' => (string) ($record['content'] ?? ''),
            'ttl' => (int) ($record['ttl'] ?? 1),
            'proxied' => (bool) ($record['proxied'] ?? false),
            'priority' => isset($record['priority']) ? (int) $record['priority'] : null,
            'modified_on' => $record['modified_on'] ?? null,
        ];
    }

    private function recordsPath(string $zone): string
    {
        if (! $this->isAllowedZone($zone)) {
            throw new IntegrationException(self::SERVICE, 'La zona indicada no está autorizada.', 403);
        }

        return "/zones/{$zone}/dns_records";
    }

    private function id(string $id): string
    {
        if (! preg_match(self::ID_PATTERN, $id)) {
            throw new IntegrationException(self::SERVICE, 'Identificador de registro no válido.', 422);
        }

        return $id;
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $body */
    private function send(string $method, string $path, array $query = [], array $body = []): Response
    {
        $token = config('services.cloudflare.api_token');

        if (blank($token) || $this->allowedZones() === []) {
            throw new IntegrationException(self::SERVICE, 'La integración con Cloudflare no está configurada (CLOUDFLARE_API_TOKEN y CLOUDFLARE_ZONE_ID).');
        }

        $response = IntegrationHttp::send(self::SERVICE, function () use ($method, $path, $query, $body, $token): Response {
            $request = IntegrationHttp::request()->withToken($token);

            return match ($method) {
                'GET', 'DELETE' => $request->send($method, self::BASE.$path, ['query' => $query]),
                default => $request->send($method, self::BASE.$path, ['json' => $body]),
            };
        });

        if ($response->failed() || $response->json('success') !== true) {
            throw IntegrationHttp::failure(self::SERVICE, $response, $this->apiErrors($response));
        }

        return $response;
    }

    /** Mensajes de error de Cloudflare, sin etiquetas y acotados. */
    private function apiErrors(Response $response): string
    {
        $messages = collect($response->json('errors', []))
            ->map(fn ($error) => is_array($error) ? trim(strip_tags((string) ($error['message'] ?? ''))) : '')
            ->filter()
            ->take(3)
            ->implode('; ');

        return Str::limit($messages, 300, '…');
    }
}
