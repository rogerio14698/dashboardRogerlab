<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditLogger;
use App\Domain\Backup\BackupService;
use Illuminate\Console\Command;

class PruneBackups extends Command
{
    protected $signature = 'backup:prune';

    protected $description = 'Elimina backups generados que superan la retención configurada (conserva siempre los más recientes)';

    public function handle(BackupService $backupService, AuditLogger $audit): int
    {
        $removed = $backupService->prune();

        if ($removed !== []) {
            $audit->record('backup.prune', null, 'success', ['removed' => $removed]);
        }

        $this->info(count($removed).' backups eliminados por retención.');

        return self::SUCCESS;
    }
}
