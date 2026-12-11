<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditLogger;
use Illuminate\Console\Command;

class AuditOrphans extends Command
{
    protected $signature = 'audit:orphans {--minutes=10 : Antigüedad mínima del intento}';

    protected $description = 'Lista los intentos de auditoría que no tienen resultado (solo lectura)';

    public function handle(AuditLogger $audit): int
    {
        $orphans = $audit->orphanedAttempts(max(1, (int) $this->option('minutes')));

        if ($orphans->isEmpty()) {
            $this->info('No hay intentos de auditoría sin resultado.');

            return self::SUCCESS;
        }

        $this->warn($orphans->count().' intentos sin resultado: revisa si la operación llegó a ejecutarse.');
        $this->table(['id', 'fecha', 'usuario', 'acción', 'destino'], $orphans->map(fn ($log): array => [
            $log->id, $log->created_at, $log->user_id ?? '-', $log->action, $log->target ?? '-',
        ])->all());

        return self::FAILURE;
    }
}
