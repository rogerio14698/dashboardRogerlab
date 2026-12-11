<?php

namespace App\Domain\Ovh;

use App\Domain\Integrations\IntegrationException;
use App\Domain\Integrations\IntegrationHttp;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

/**
 * Cliente de la API de OVHcloud con firma por petición (documentación oficial: la firma es
 * "$1$" + SHA1_HEX(AS+"+"+CK+"+"+METHOD+"+"+URL+"+"+BODY+"+"+TIMESTAMP)). Solo se usan rutas que construye el
 * propio servicio; los nombres de servicio se validan antes de llegar aquí.
 */
class OvhClient
{
    private const SERVICE = 'OVHcloud';

    /** Endpoints oficiales permitidos: evita que una configuración errónea envíe las claves a otro host. */
    private const ALLOWED_HOSTS = ['eu.api.ovh.com', 'ca.api.ovh.com', 'api.us.ovhcloud.com'];

    public function configured(): bool
    {
        return filled(config('services.ovh.application_key'))
            && filled(config('services.ovh.application_secret'))
            && filled(config('services.ovh.consumer_key'));
    }

    /** @return array<mixed> */
    public function get(string $path): array
    {
        return $this->call('GET', $path);
    }

    /** @return array<mixed> */
    public function post(string $path): array
    {
        return $this->call('POST', $path);
    }

    /** @return array<mixed> */
    private function call(string $method, string $path): array
    {
        if (! $this->configured()) {
            throw new IntegrationException(self::SERVICE, 'La integración con OVHcloud no está configurada.');
        }

        $url = $this->endpoint().'/'.ltrim($path, '/');
        $timestamp = $this->timestamp();
        $body = '';
        $signature = '$1$'.sha1(implode('+', [
            config('services.ovh.application_secret'), config('services.ovh.consumer_key'), $method, $url, $body, $timestamp,
        ]));

        $response = IntegrationHttp::send(self::SERVICE, fn (): Response => IntegrationHttp::request()
            ->withHeaders([
                'X-Ovh-Application' => config('services.ovh.application_key'),
                'X-Ovh-Consumer' => config('services.ovh.consumer_key'),
                'X-Ovh-Timestamp' => (string) $timestamp,
                'X-Ovh-Signature' => $signature,
            ])
            ->withBody($body, 'application/json')
            ->send($method, $url));

        if ($response->failed()) {
            throw $this->failure($response);
        }

        $data = $response->json();

        if (! is_array($data) && ! is_scalar($data) && $data !== null) {
            throw new IntegrationException(self::SERVICE, 'OVHcloud ha devuelto una respuesta no válida.');
        }

        return is_array($data) ? $data : ['value' => $data];
    }

    private function failure(Response $response): IntegrationException
    {
        $detail = match ($response->status()) {
            401, 403 => 'credenciales o permisos insuficientes para esta operación',
            404 => 'recurso no encontrado',
            429 => 'demasiadas peticiones',
            default => '',
        };

        return IntegrationHttp::failure(self::SERVICE, $response, $detail);
    }

    private function endpoint(): string
    {
        $endpoint = rtrim((string) config('services.ovh.endpoint'), '/');
        $host = parse_url($endpoint, PHP_URL_HOST);

        if (parse_url($endpoint, PHP_URL_SCHEME) !== 'https' || ! in_array($host, self::ALLOWED_HOSTS, true)) {
            throw new IntegrationException(self::SERVICE, 'El endpoint de OVHcloud configurado no es uno de los oficiales.');
        }

        return $endpoint;
    }

    /** Hora del servidor de OVHcloud (la firma la rechaza si el reloj local se desvía). */
    private function timestamp(): int
    {
        $delta = Cache::get('ovh.time_delta');

        if (! is_int($delta)) {
            $response = IntegrationHttp::send(self::SERVICE, fn (): Response => IntegrationHttp::request()->get($this->endpoint().'/auth/time'));
            $body = trim($response->body());

            if (! $response->successful() || ! ctype_digit($body)) {
                // Sin hora fiable se usa la local, pero no se cachea: la siguiente petición lo reintentará.
                return time();
            }

            $delta = (int) $body - time();
            Cache::put('ovh.time_delta', $delta, 3600);
        }

        return time() + $delta;
    }
}
