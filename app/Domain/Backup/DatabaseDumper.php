<?php

namespace App\Domain\Backup;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Volcado lógico y consistente de MariaDB/MySQL (mariadb-dump --single-transaction). Nunca se copian los
 * ficheros activos del motor. El comando se ejecuta sin shell (array de argumentos) y la contraseña viaja
 * por variable de entorno, no por línea de comandos.
 */
class DatabaseDumper
{
    private const DUMP_TIMEOUT_SECONDS = 1800;

    public function configured(): bool
    {
        return filled(config('backup.database.name')) && filled(config('backup.database.username'));
    }

    public function databaseName(): string
    {
        return (string) config('backup.database.name');
    }

    /** @throws RuntimeException */
    public function dump(string $targetFile): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('El volcado de base de datos no está configurado (BACKUP_DB_NAME y BACKUP_DB_USERNAME).');
        }

        $config = config('backup.database');
        $command = [
            (string) $config['binary'],
            '--single-transaction', '--routines', '--triggers', '--events',
            '--host='.$config['host'],
            '--port='.(int) $config['port'],
            '--user='.$config['username'],
            '--result-file='.$targetFile,
            '--databases', $config['name'],
        ];

        $result = Process::timeout(self::DUMP_TIMEOUT_SECONDS)
            ->env(['MYSQL_PWD' => (string) ($config['password'] ?? '')])
            ->run($command);

        if ($result->failed() || ! is_file($targetFile) || filesize($targetFile) === 0) {
            // Se registra solo el código de salida: la salida de error podría incluir datos de conexión.
            Log::warning('El volcado de base de datos ha fallado.', ['exit_code' => $result->exitCode()]);

            throw new RuntimeException('No se pudo generar el volcado de la base de datos.');
        }
    }
}
