<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditLogger;
use App\Domain\Backup\BackupService;
use Illuminate\Console\Command;
use Throwable;

class CreateBackup extends Command
{
    protected $signature = 'backup:run {sources?* : Source keys to include} {--all : Include every available source}';

    protected $description = 'Create a server backup ZIP outside the web request';

    public function handle(BackupService $backupService, AuditLogger $audit): int
    {
        $sources = $backupService->sources();
        $requested = $this->option('all')
            ? array_keys(array_filter($sources, static fn (array $source): bool => $source['available']))
            : $this->argument('sources');

        if ($requested === []) {
            $this->error('Indica fuentes, por ejemplo: php artisan backup:run env web');
            $this->line('Fuentes disponibles: ' . implode(', ', array_keys($sources)));

            return self::INVALID;
        }

        try {
            $path = $audit->perform(
                'backup.create', null, ['sources' => $requested, 'origin' => 'console'],
                fn (): string => $backupService->create($requested),
                fn (string $path): array => [basename($path), ['sources' => $requested, 'origin' => 'console', 'skipped_unreadable' => count($backupService->skippedFiles())]],
                ['sources' => $requested, 'origin' => 'console'],
            );
        } catch (Throwable $exception) {
            // perform() ya ha registrado `failed`; AuditUnavailableException cancela el backup antes de empezar.
            $this->error($exception instanceof \RuntimeException ? $exception->getMessage() : 'El backup ha fallado: '.$exception::class);

            return self::FAILURE;
        }
        $this->info('Backup creado: ' . $path);
        if ($backupService->skippedFiles() !== []) {
            $this->warn(count($backupService->skippedFiles()) . ' ficheros ilegibles omitidos (ver backup-manifest.json).');
        }

        return self::SUCCESS;
    }
}
