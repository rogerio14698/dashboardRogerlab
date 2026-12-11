<?php

namespace App\Domain\Ovh;

use App\Domain\Integrations\IntegrationException;
use App\Domain\Locking\LockBusyException;
use App\Domain\Locking\LockUnavailableException;
use App\Domain\Locking\OperationLock;

/** Consulta de VPS y servicios, y reinicio de un VPS. No contrata, cancela ni modifica servicios. */
class OvhVpsService
{
    public const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{1,98}$/';

    private const MAX_ITEMS = 10;

    private const REBOOT_LOCK_SECONDS = 300;

    public function __construct(private readonly OvhClient $client, private readonly OperationLock $locks)
    {
    }

    public function configured(): bool
    {
        return $this->client->configured();
    }

    /**
     * @return list<array<string, mixed>> Datos permitidos de cada VPS.
     *
     * @throws IntegrationException
     */
    public function vps(): array
    {
        $names = array_slice(array_values(array_filter($this->client->get('/vps'), 'is_string')), 0, self::MAX_ITEMS);

        return array_map(function (string $name): array {
            $this->assertName($name);
            $data = $this->client->get('/vps/'.rawurlencode($name));
            $info = $this->client->get('/vps/'.rawurlencode($name).'/serviceInfos');

            return [
                'name' => $name,
                'display_name' => data_get($data, 'displayName'),
                'state' => data_get($data, 'state'),
                'model' => data_get($data, 'model.name'),
                'vcore' => data_get($data, 'vcore'),
                'memory_mb' => data_get($data, 'memoryLimit'),
                'disk_gb' => data_get($data, 'model.disk'),
                'zone' => data_get($data, 'zone'),
                'netboot_mode' => data_get($data, 'netbootMode'),
                'status' => data_get($info, 'status'),
                'creation' => data_get($info, 'creation'),
                'expiration' => data_get($info, 'expiration'),
            ];
        }, $names);
    }

    /**
     * Servicios contratados (solo lectura).
     *
     * @return list<array<string, mixed>>
     *
     * @throws IntegrationException
     */
    public function services(): array
    {
        $ids = array_slice(array_values(array_filter($this->client->get('/services'), 'is_int')), 0, self::MAX_ITEMS);

        return array_map(function (int $id): array {
            $data = $this->client->get('/services/'.$id);

            return [
                'id' => $id,
                'name' => data_get($data, 'resource.displayName') ?? data_get($data, 'resource.name'),
                'product' => data_get($data, 'resource.product.name'),
                'state' => data_get($data, 'resource.state'),
                'expiration' => data_get($data, 'billing.expirationDate'),
            ];
        }, $ids);
    }

    /**
     * Solicita el reinicio. El VPS debe figurar en la propia cuenta: no se acepta un nombre arbitrario.
     *
     * @return array<string, mixed> Tarea devuelta por OVHcloud.
     *
     * @throws IntegrationException
     */
    public function reboot(string $name): array
    {
        $this->assertName($name);

        if (! in_array($name, $this->client->get('/vps'), true)) {
            throw new IntegrationException('OVHcloud', 'El VPS indicado no pertenece a esta cuenta.');
        }

        // Evita un doble reinicio por doble envío o peticiones concurrentes: el bloqueo se mantiene unos minutos
        // tras una petición aceptada y se libera de inmediato si OVHcloud la rechaza.
        // Falla cerrado: si no se puede garantizar el bloqueo, no se envía la petición a OVHcloud.
        try {
            $lock = $this->locks->acquire('ovh.reboot.'.$name, self::REBOOT_LOCK_SECONDS);
        } catch (LockBusyException) {
            throw new IntegrationException('OVHcloud', 'Ya se ha solicitado un reinicio de este VPS hace pocos minutos. Espera antes de volver a intentarlo.', 409);
        } catch (LockUnavailableException) {
            throw new IntegrationException('OVHcloud', 'No se puede garantizar que no haya otro reinicio en curso (bloqueo no disponible). No se ha enviado la petición.', 503);
        }

        try {
            $task = $this->client->post('/vps/'.rawurlencode($name).'/reboot');
        } catch (IntegrationException $exception) {
            $this->locks->release($lock);

            throw $exception;
        }

        return ['id' => data_get($task, 'id'), 'state' => data_get($task, 'state'), 'type' => data_get($task, 'type')];
    }

    private function assertName(string $name): void
    {
        if (! preg_match(self::NAME_PATTERN, $name)) {
            throw new IntegrationException('OVHcloud', 'Nombre de servicio no válido.');
        }
    }
}
