<?php

namespace Tests\Concerns;

use App\Domain\Database\DatabaseAccess;
use App\Domain\Database\RowMutator;
use App\Http\Controllers\DatabaseController;
use Illuminate\Support\Facades\DB;

/**
 * Arnés del explorador para pruebas con SQLite en memoria (NO MariaDB). Las consultas de metadatos
 * (SHOW TABLES / DESCRIBE) se sustituyen por la lista de columnas que cada prueba declara con el formato
 * de DESCRIBE; las consultas de datos (SELECT/UPDATE/DELETE) se ejecutan de verdad en SQLite.
 */
trait FakesDatabaseExplorer
{
    /** @var list<string> */
    protected array $queries = [];

    /** @var list<array{string, array}> */
    protected array $queryLog = [];

    protected function col(string $name, string $type, string $key = '', bool $nullable = false, mixed $default = null, string $extra = ''): array
    {
        return compact('name', 'type', 'key', 'nullable', 'default', 'extra');
    }

    /** @param array<string, list<array>> $metadata tabla => columnas en formato DESCRIBE */
    protected function fakeExplorer(array $metadata): void
    {
        $this->app->instance(DatabaseAccess::class, new class extends DatabaseAccess {
            protected function all(): array
            {
                return ['main'];
            }
        });

        $this->app->bind(DatabaseController::class, fn ($app) => new class($app->make(DatabaseAccess::class), $app->make(RowMutator::class), $metadata) extends DatabaseController {
            public function __construct(DatabaseAccess $access, RowMutator $mutator, private array $metadata)
            {
                parent::__construct($access, $mutator);
            }

            protected function tables(string $database): array
            {
                return array_keys($this->metadata);
            }

            protected function columns(string $database, string $table): array
            {
                return $this->metadata[$table];
            }
        });
    }

    protected function listenToQueries(): void
    {
        DB::listen(function ($query) {
            $this->queries[] = strtolower($query->sql);
            $this->queryLog[] = [strtolower($query->sql), $query->bindings];
        });
    }

    /** @return list<string> Consultas registradas que contienen el fragmento (en minúsculas). */
    protected function queriesContaining(string $fragment): array
    {
        return array_values(array_filter($this->queries, fn (string $sql) => str_contains($sql, strtolower($fragment))));
    }
}
