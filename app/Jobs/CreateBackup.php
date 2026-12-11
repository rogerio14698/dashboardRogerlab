<?php

namespace App\Jobs;

use App\Domain\Audit\AuditLogger;
use App\Domain\Backup\BackupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class CreateBackup implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Debe ser menor que etry_after de la conexión de cola (config/queue.php) para que no se reentregue en curso. */
    public int $timeout = 3600;

    /** Un backup fallido no se reintenta solo: se vuelve a lanzar a mano tras revisar el motivo. */
    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public array $sourceKeys, public ?string $requestedName = null, public ?int $userId = null)
    {
    }

    public function handle(BackupService $backupService, AuditLogger $audit): void
    {
        // Intento previo estricto (atribuido a quien encoló el backup: el job no tiene sesión) y cierre garantizado.
        // Una excepción se relanza intacta para que la cola marque el job como fallido.
        $audit->perform(
            'backup.create', $this->requestedName, ['sources' => $this->sourceKeys],
            fn (): string => $backupService->create($this->sourceKeys, $this->requestedName),
            fn (string $path): array => [basename($path), [
                'sources' => $this->sourceKeys,
                'size_bytes' => filesize($path),
                'skipped_unreadable' => count($backupService->skippedFiles()),
            ]],
            ['sources' => $this->sourceKeys],
            $this->userId,
        );
    }
    public function failed(Throwable $exception): void
    {
        report($exception);
    }
}
