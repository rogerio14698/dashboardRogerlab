<?php

namespace App\Domain\Database;

use Illuminate\Support\Facades\DB;

/**
 * Regla única de qué bases de datos puede ver y modificar el explorador: ningún esquema interno
 * de MariaDB ni la base de datos que usa el propio dashboard (la de la conexión activa).
 */
class DatabaseAccess
{
    private const SYSTEM_DATABASES = ['information_schema', 'performance_schema', 'mysql', 'sys'];

    /** @return list<string> Nombres en minúsculas. */
    public function blocked(): array
    {
        return array_values(array_filter([...self::SYSTEM_DATABASES, strtolower($this->dashboardDatabase())], fn (string $name) => $name !== ''));
    }

    /** Base de datos de la conexión activa de Laravel; no se escribe a mano. */
    protected function dashboardDatabase(): string
    {
        return (string) DB::connection()->getDatabaseName();
    }

    public function isBlocked(string $database): bool
    {
        return in_array(strtolower($database), $this->blocked(), true);
    }

    /** @return list<string> Bases que el panel puede administrar. */
    public function allowed(): array
    {
        return array_values(array_filter($this->all(), fn (string $name) => ! $this->isBlocked($name)));
    }

    /** @return list<string> Todas las bases visibles para el usuario de MariaDB, sin filtrar. */
    protected function all(): array
    {
        return collect(DB::select('SHOW DATABASES'))
            ->map(fn (object $row) => (string) $row->{'Database'})
            ->all();
    }
}
