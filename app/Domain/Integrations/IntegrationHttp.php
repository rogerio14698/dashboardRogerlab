<?php

namespace App\Domain\Integrations;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Base común de las integraciones HTTP: timeouts uniformes, indisponibilidad del proveedor traducida a
 * IntegrationException y logs sin secretos. Cada integración construye aquí sus peticiones.
 */
final class IntegrationHttp
{
    public const TIMEOUT_SECONDS = 10;

    public const CONNECT_TIMEOUT_SECONDS = 5;

    public static function request(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT_SECONDS)->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)->acceptJson();
    }

    /**
     * Ejecuta la petición y traduce los fallos de conexión. No interpreta el estado HTTP: eso lo decide
     * cada integración con {@see self::failure()}.
     *
     * @param  callable(): Response  $call
     */
    public static function send(string $service, callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            Log::warning('Integración no disponible.', ['service' => $service]);

            throw new IntegrationException($service, "No se ha podido conectar con {$service}.");
        }
    }

    /** Excepción para una respuesta HTTP de error. Solo se registran el servicio y el estado. */
    public static function failure(string $service, Response $response, string $detail = ''): IntegrationException
    {
        Log::warning('Integración ha devuelto un error.', ['service' => $service, 'status' => $response->status()]);

        $message = "{$service} ha respondido con un error (HTTP {$response->status()})";

        return new IntegrationException($service, $detail !== '' ? "{$message}: {$detail}" : $message.'.', $response->status());
    }
}
