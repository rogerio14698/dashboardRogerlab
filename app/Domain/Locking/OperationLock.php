<?php

namespace App\Domain\Locking;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Bloqueos de exclusión mutua para operaciones sensibles. Falla cerrado: si el almacén de caché no puede
 * garantizar un bloqueo compartido entre procesos, lanza LockUnavailableException en lugar de continuar sin
 * protección. Almacenes válidos en producción: database (tablas `cache` y `cache_locks`), file, redis, memcached.
 */
class OperationLock
{
    /**
     * @throws LockBusyException si otro proceso lo tiene.
     * @throws LockUnavailableException si no se puede garantizar.
     */
    public function acquire(string $key, int $seconds): Lock
    {
        try {
            $store = Cache::store()->getStore();

            if (! $store instanceof LockProvider || $store instanceof NullStore) {
                throw new LockUnavailableException('El almacén de caché configurado no admite bloqueos.');
            }

            // El almacén `array` solo vive dentro de un proceso: únicamente es aceptable en las pruebas.
            if ($store instanceof ArrayStore && ! app()->runningUnitTests()) {
                throw new LockUnavailableException('El almacén de caché `array` no protege entre procesos.');
            }

            $lock = $store->lock($key, $seconds);
            $acquired = $lock->get();
        } catch (LockException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            throw new LockUnavailableException('No se pudo adquirir el bloqueo (¿falta la tabla cache_locks o hay un fallo de conexión?).', 0, $exception);
        }

        if (! $acquired) {
            throw new LockBusyException('La operación ya está en curso.');
        }

        return $lock;
    }

    /** Libera sin enmascarar el resultado de la operación si el almacén falla; el bloqueo caduca solo. */
    public function release(Lock $lock): void
    {
        try {
            $lock->release();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
