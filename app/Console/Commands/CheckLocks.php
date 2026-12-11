<?php

namespace App\Console\Commands;

use App\Domain\Locking\LockException;
use App\Domain\Locking\OperationLock;
use Illuminate\Console\Command;

class CheckLocks extends Command
{
    protected $signature = 'ops:check-locks';

    protected $description = 'Comprueba que el almacén de caché admite bloqueos entre procesos (reinicio OVH, backups, scheduler)';

    public function handle(OperationLock $locks): int
    {
        $driver = (string) config('cache.default');

        try {
            $lock = $locks->acquire('ops.check-locks', 30);
            $locks->release($lock);
        } catch (LockException $exception) {
            $this->error("Almacén «{$driver}»: {$exception->getMessage()}");
            $this->line('Con CACHE_STORE=database hacen falta las tablas `cache` y `cache_locks` (migración 0001_01_01_000001_create_cache_table). Aplícala a mano en producción tras revisarla.');

            return self::FAILURE;
        }

        $this->info("Almacén «{$driver}»: los bloqueos funcionan.");

        return self::SUCCESS;
    }
}
