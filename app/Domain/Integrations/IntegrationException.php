<?php

namespace App\Domain\Integrations;

use RuntimeException;
use Throwable;

/**
 * Error de una integración externa. El mensaje es seguro para mostrarlo al usuario: nunca incluye
 * credenciales, cabeceras ni cuerpos de respuesta completos.
 */
class IntegrationException extends RuntimeException
{
    public function __construct(
        public readonly string $service,
        string $userMessage,
        public readonly ?int $status = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($userMessage, $status ?? 0, $previous);
    }
}
