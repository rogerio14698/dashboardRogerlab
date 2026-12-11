<?php

namespace App\Domain\Database;

/** Clasificación de tipos de columna (formato de DESCRIBE) para búsqueda, orden y presentación. */
final class ColumnType
{
    private const BINARY = ['tinyblob', 'blob', 'mediumblob', 'longblob', 'binary', 'varbinary', 'geometry', 'point', 'linestring',
        'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection'];

    private const LONG_TEXT = ['tinytext', 'text', 'mediumtext', 'longtext', 'json'];

    private const SEARCHABLE = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'enum', 'set'];

    public static function base(array $column): string
    {
        return preg_match('/^\s*([a-z0-9]+)/i', (string) ($column['type'] ?? ''), $m) ? strtolower($m[1]) : '';
    }

    /** Datos binarios: nunca se muestran ni se buscan. */
    public static function isBinary(array $column): bool
    {
        return in_array(self::base($column), self::BINARY, true);
    }

    public static function isBit(array $column): bool
    {
        return self::base($column) === 'bit';
    }

    /** Columnas con sentido para una búsqueda textual (sin CAST). */
    public static function isSearchable(array $column): bool
    {
        return in_array(self::base($column), self::SEARCHABLE, true);
    }

    /** Texto que puede ser enorme: se recorta en la consulta para no cargarlo entero. */
    public static function needsPreview(array $column): bool
    {
        $base = self::base($column);

        if (in_array($base, self::LONG_TEXT, true)) {
            return true;
        }

        return in_array($base, ['char', 'varchar'], true)
            && preg_match('/\((\d+)\)/', (string) $column['type'], $m) === 1
            && (int) $m[1] > CellPresenter::PREVIEW_LENGTH;
    }

    /** Columnas baratas y deterministas para ordenar cuando la tabla no tiene clave primaria. */
    public static function isOrderable(array $column): bool
    {
        return ! self::isBinary($column) && ! in_array(self::base($column), self::LONG_TEXT, true);
    }
}
