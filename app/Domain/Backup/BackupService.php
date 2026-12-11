<?php

namespace App\Domain\Backup;

use App\Domain\Locking\LockBusyException;
use App\Domain\Locking\LockUnavailableException;
use App\Domain\Locking\OperationLock;
use Illuminate\Support\Facades\File;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use ZipArchive;

class BackupService
{
    /** Duración del bloqueo de creación: algo más que el timeout del job (3600 s) para que no caduque durante un backup vivo. */
    public const CREATE_LOCK_SECONDS = 3700;

    public function __construct(private readonly DatabaseDumper $dumper, private readonly OperationLock $locks)
    {
    }

    public function sources(): array
    {
        return collect(config('backup.sources', []))
            ->map(function (array $source): array {
                $path = $source['path'];

                if (($source['type'] ?? null) === 'database') {
                    return $source + ['available' => $this->dumper->configured()];
                }

                return $source + [
                    'available' => is_string($path) && $path !== '' && file_exists($path),
                ];
            })
            ->all();
    }

    public function projectEnvSources(): array
    {
        $root = config('backup.projects_path');

        if (!is_dir($root)) {
            return [];
        }

        $projects = [];
        foreach (File::directories($root) as $projectPath) {
            $envPath = $projectPath . DIRECTORY_SEPARATOR . '.env';

            if (!is_file($envPath)) {
                continue;
            }

            $project = basename($projectPath);
            $key = 'project_env:' . $project;
            $projects[$key] = [
                'label' => $project . ' · .env',
                'description' => 'Variables de entorno del proyecto.',
                'path' => $envPath,
                'type' => 'file',
                'available' => true,
            ];
        }

        ksort($projects);

        return $projects;
    }

    /** Prefijos de ficheros de trabajo: nunca son backups utilizables. */
    private const WORK_PREFIXES = ['building-', 'dump-'];

    /** Antigüedad a partir de la cual un resto de trabajo (backup interrumpido) se considera huérfano. */
    private const STALE_WORK_FILE_SECONDS = 86400;

    /** @var list<string> Rutas relativas omitidas por no poder leerse en la última creación. */
    private array $skipped = [];

    /** @return list<string> */
    public function skippedFiles(): array
    {
        return $this->skipped;
    }

    /** @return list<string> Backups completos (generados o subidos), sin ficheros de trabajo. */
    private function completedBackups(): array
    {
        return array_values(array_filter(
            File::glob($this->storagePath() . DIRECTORY_SEPARATOR . '*.zip') ?: [],
            fn (string $file): bool => !$this->isWorkFile(basename($file)),
        ));
    }

    private function isWorkFile(string $name): bool
    {
        foreach (self::WORK_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function latest(): ?array
    {
        $files = $this->completedBackups();

        if ($files === []) {
            return null;
        }

        usort($files, static fn (string $left, string $right): int => filemtime($right) <=> filemtime($left));
        $file = $files[0];

        return [
            'name' => basename($file),
            'size' => $this->formatBytes(filesize($file)),
            'created_at' => now()->setTimestamp(filemtime($file)),
        ];
    }

    /**
     * Crea un backup. Solo puede haber uno a la vez (job, consola o reentrega de la cola): comparten el directorio
     * de trabajo y el volcado. Si no se puede garantizar el bloqueo, no se crea nada.
     *
     * @throws RuntimeException
     */
    public function create(array $sourceKeys, ?string $requestedName = null): string
    {
        try {
            $lock = $this->locks->acquire('backup.create', self::CREATE_LOCK_SECONDS);
        } catch (LockBusyException $exception) {
            throw new RuntimeException('Ya hay un backup en curso; no se inicia otro.', 0, $exception);
        } catch (LockUnavailableException $exception) {
            throw new RuntimeException('No se puede garantizar que no haya otro backup en curso (bloqueo no disponible); no se ha iniciado.', 0, $exception);
        }

        try {
            return $this->performCreate($sourceKeys, $requestedName);
        } finally {
            $this->locks->release($lock);
        }
    }

    private function performCreate(array $sourceKeys, ?string $requestedName): string
    {
        $selected = array_values(array_unique(array_filter($sourceKeys, 'is_string')));
        $sources = $this->sources() + $this->projectEnvSources();
        $unknown = array_diff($selected, array_keys($sources));

        if ($selected === [] || $unknown !== []) {
            throw new RuntimeException('Selecciona al menos una fuente de backup valida.');
        }

        $this->skipped = [];
        $this->ensureStorage();
        $path = $this->storagePath() . DIRECTORY_SEPARATOR . 'building-' . bin2hex(random_bytes(8)) . '.zip';
        $archive = new ZipArchive();

        if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el archivo de backup.');
        }

        $manifest = [
            'created_at' => now()->toIso8601String(),
            'sources' => [],
            'excluded' => config('backup.exclude', []),
        ];
        $temporary = [];

        try {
            foreach ($selected as $key) {
                $source = $sources[$key];

                if ($source['type'] === 'database') {
                    $dump = $this->storagePath() . DIRECTORY_SEPARATOR . 'dump-' . bin2hex(random_bytes(8)) . '.sql';
                    $temporary[] = $dump;
                    $this->dumper->dump($dump);
                    $this->add($archive->addFile($dump, 'sources/' . $key . '/' . $this->dumper->databaseName() . '.sql'));
                    $manifest['sources'][$key] = ['status' => 'included', 'method' => 'logical-dump'];
                    continue;
                }

                $sourcePath = $source['path'];

                if (!is_string($sourcePath) || $sourcePath === '' || !file_exists($sourcePath)) {
                    $manifest['sources'][$key] = ['status' => 'unavailable'];
                    continue;
                }

                $manifest['sources'][$key] = ['status' => 'included'];
                $this->addPath($archive, $sourcePath, 'sources/' . $key, $source['type']);
            }

            $manifest['skipped_unreadable'] = ['count' => count($this->skipped), 'examples' => array_slice($this->skipped, 0, 20)];
            $this->add($archive->addFromString('backup-manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)));

            if (!$archive->close()) {
                throw new RuntimeException('No se pudo finalizar el archivo de backup.');
            }
        } catch (\Throwable $exception) {
            @$archive->close();
            File::delete($path);

            throw $exception;
        } finally {
            array_map([File::class, 'delete'], $temporary);
        }

        if (filesize($path) > config('backup.max_size_mb', 4096) * 1024 * 1024) {
            File::delete($path);
            throw new RuntimeException('El backup supera el limite configurado.');
        }

        $size = filesize($path);
        $finalName = $this->safeArchiveName($requestedName, $size === false ? 0 : $size, $path);
        $finalPath = $this->storagePath() . DIRECTORY_SEPARATOR . $finalName;

        if ($finalPath !== $path) {
            File::move($path, $finalPath);
        }

        @chmod($finalPath, 0600);
        file_put_contents($finalPath . '.sha256', hash_file('sha256', $finalPath) . "\n");
        @chmod($finalPath . '.sha256', 0600);

        return $finalPath;
    }

    /**
     * Comprueba que el ZIP se abre, que su estructura es consistente, que contiene el manifiesto y que
     * coincide con el SHA-256 registrado al crearlo. No extrae nada.
     *
     * @return array{ok: bool, checks: array<string, bool>, sha256: ?string}
     */
    public function verify(string $name): array
    {
        $path = $this->pathForDownload($name);
        $archive = new ZipArchive();
        $opened = $archive->open($path, ZipArchive::CHECKCONS) === true;
        $manifest = $opened && $archive->locateName('backup-manifest.json') !== false;
        $hasEntries = $opened && $archive->numFiles > 1;
        $opened && $archive->close();

        $sha = hash_file('sha256', $path) ?: null;
        $recorded = is_file($path . '.sha256') ? trim((string) file_get_contents($path . '.sha256')) : null;
        $checks = [
            'zip_valido' => $opened,
            'manifiesto' => $manifest,
            'contenido' => $hasEntries,
            'sha256' => $recorded !== null && $sha !== null && hash_equals($recorded, $sha),
        ];

        // Los puntos de retorno subidos no tienen suma registrada: solo cuentan las comprobaciones de estructura.
        $applicable = $recorded === null ? array_diff_key($checks, ['sha256' => true]) : $checks;

        return ['ok' => !in_array(false, $applicable, true), 'checks' => $checks, 'sha256' => $sha];
    }

    /**
     * Retención: elimina los backups generados (no los puntos de retorno subidos) más antiguos que
     * backup.retention_days, conservando siempre los backup.keep_last más recientes.
     *
     * @return list<string> Nombres eliminados.
     */
    public function prune(): array
    {
        $days = (int) config('backup.retention_days', 30);
        $keep = max(1, (int) config('backup.keep_last', 3));

        if ($days < 1) {
            return [];
        }

        $files = $this->completedBackups();
        usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        $files = array_values(array_filter($files, static fn (string $file): bool => !str_starts_with(basename($file), 'restore-point-')));

        $limit = now()->subDays($days)->getTimestamp();
        $removed = [];

        foreach (array_slice($files, $keep) as $file) {
            if (filemtime($file) < $limit) {
                File::delete([$file, $file . '.sha256']);
                $removed[] = basename($file);
            }
        }

        // Restos de backups interrumpidos (ZIP en construcción y volcados temporales).
        $stale = now()->getTimestamp() - self::STALE_WORK_FILE_SECONDS;
        foreach (array_merge(File::glob($this->storagePath() . '/building-*.zip') ?: [], File::glob($this->storagePath() . '/dump-*.sql') ?: []) as $leftover) {
            if (filemtime($leftover) < $stale) {
                File::delete($leftover);
                $removed[] = basename($leftover);
            }
        }

        return $removed;
    }

    private function add(bool $result): void
    {
        if (!$result) {
            throw new RuntimeException('No se pudo añadir un archivo al backup.');
        }
    }

    private function ensureStorage(): void
    {
        File::ensureDirectoryExists($this->storagePath(), 0700);
        @chmod($this->storagePath(), 0700);
    }

    public function storeUpload(UploadedFile $upload): string
    {
        if (strtolower($upload->getClientOriginalExtension()) !== 'zip') {
            throw new RuntimeException('Solo se aceptan archivos ZIP validos.');
        }

        $archive = new ZipArchive();
        if ($archive->open($upload->getRealPath()) !== true) {
            throw new RuntimeException('El archivo ZIP no se puede abrir.');
        }
        $archive->close();

        $this->ensureStorage();
        $name = 'restore-point-' . now()->format('Ymd-His') . '-' . $upload->hashName();

        $stored = $upload->move($this->storagePath(), $name)->getPathname();
        @chmod($stored, 0600);

        return $stored;
    }

    public function delete(string $path): void
    {
        if (is_file($path)) {
            File::delete($path);
        }
    }

    public function pathForDownload(string $name): string
    {
        $safeName = basename($name);
        $path = $this->storagePath() . DIRECTORY_SEPARATOR . $safeName;

        if ($safeName !== $name || !str_ends_with($safeName, '.zip') || $this->isWorkFile($safeName) || !is_file($path)) {
            throw new RuntimeException('El backup solicitado no existe.');
        }

        return $path;
    }

    private function addPath(ZipArchive $archive, string $path, string $prefix, string $type): void
    {
        if ($type === 'file') {
            $this->add($archive->addFile($path, $prefix . '/' . basename($path)));
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            // Los enlaces simbólicos no se siguen: podrían apuntar fuera de la fuente seleccionada.
            if ($file->isLink() || !$file->isFile() || $this->isExcluded($file->getPathname())) {
                continue;
            }

            $relative = ltrim(str_replace($path, '', $file->getPathname()), DIRECTORY_SEPARATOR);

            if (!is_readable($file->getPathname())) {
                // ZipArchive lee los ficheros al cerrar: un fichero ilegible haría fallar todo el backup sin explicación.
                $this->skipped[] = $prefix . '/' . str_replace(DIRECTORY_SEPARATOR, '/', $relative);
                continue;
            }

            $this->add($archive->addFile($file->getPathname(), $prefix . '/' . str_replace(DIRECTORY_SEPARATOR, '/', $relative)));
        }
    }

    private function isExcluded(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);
        $excludes = config('backup.exclude', []);
        // El directorio de backups nunca es origen: evita que un ZIP incluya copias anteriores o a sí mismo.
        $excludes[] = $this->storagePath();
        $excludes[] = (string) realpath($this->storagePath());

        foreach (array_filter($excludes) as $excluded) {
            $excluded = rtrim(str_replace('\\', '/', $excluded), '/');

            if ($normalized === $excluded || str_starts_with($normalized, $excluded . '/')) {
                return true;
            }
        }

        return false;
    }

    private function storagePath(): string
    {
        return config('backup.storage_path', storage_path('app/private/backups'));
    }

    private function safeArchiveName(?string $requestedName, int $size = 0, ?string $currentPath = null): string
    {
        $base = $requestedName ? preg_replace('/[^a-zA-Z0-9_-]+/', '-', trim($requestedName)) : 'rogerlab';
        $base = trim((string) $base, '-_') ?: 'rogerlab';
        // Los prefijos reservados (ficheros de trabajo y puntos de retorno subidos) no se pueden elegir como nombre.
        if ($this->isWorkFile($base . '-') || str_starts_with($base, 'restore-point')) {
            $base = 'backup-' . $base;
        }
        $suffix = $requestedName ? '' : '-' . now()->format('Ymd-His') . '-' . max(1, (int) ceil($size / 1024 / 1024)) . 'MB';
        $name = $base . $suffix . '.zip';
        $path = $this->storagePath() . DIRECTORY_SEPARATOR . $name;

        if ($currentPath !== null && $path === $currentPath) {
            return $name;
        }

        if (is_file($path)) {
            $name = $base . '-' . now()->format('Ymd-His') . '-' . bin2hex(random_bytes(2)) . $suffix . '.zip';
        }

        return $name;
    }

    private function formatBytes(int|false $bytes): string
    {
        if ($bytes === false) {
            return 'Desconocido';
        }

        return match (true) {
            $bytes >= 1024 ** 3 => number_format($bytes / (1024 ** 3), 2) . ' GB',
            $bytes >= 1024 ** 2 => number_format($bytes / (1024 ** 2), 2) . ' MB',
            $bytes >= 1024 => number_format($bytes / 1024, 2) . ' KB',
            default => $bytes . ' B',
        };
    }
}
