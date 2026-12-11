<?php

namespace App\Domain\Database;

/**
 * Decide qué columna identifica una fila. Solo una clave primaria de exactamente una columna es válida:
 * con clave compuesta o sin clave, la tabla es de solo lectura.
 */
final class PrimaryKey
{
    /**
     * @param  array<int, array{name: string, key: string}>  $columns  Columnas en el formato de DESCRIBE.
     * @return string|null Nombre de la única columna PRI, o null si hay cero o varias.
     */
    public static function single(array $columns): ?string
    {
        $primary = array_values(array_filter($columns, static fn (array $column): bool => ($column['key'] ?? '') === 'PRI'));

        return count($primary) === 1 ? (string) $primary[0]['name'] : null;
    }
}
