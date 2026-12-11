<?php

namespace App\Domain\Database;

use JsonException;

/**
 * Valida y normaliza valores según el tipo real de la columna (formato de DESCRIBE). Nunca convierte en
 * silencio un valor inválido en otro: si no encaja en el tipo, lanza InvalidColumnValue.
 *
 * Los valores siguen enviándose como parámetros SQL; esta clase solo decide si son aceptables.
 */
final class ColumnValue
{
    private const INT_RANGES = [
        'tinyint' => ['-128', '127', '255'],
        'smallint' => ['-32768', '32767', '65535'],
        'mediumint' => ['-8388608', '8388607', '16777215'],
        'int' => ['-2147483648', '2147483647', '4294967295'],
        'integer' => ['-2147483648', '2147483647', '4294967295'],
        'bigint' => ['-9223372036854775808', '9223372036854775807', '18446744073709551615'],
    ];

    private const TEXT_BYTES = ['tinytext' => 255, 'text' => 65535, 'mediumtext' => 16777215, 'longtext' => 4294967295];

    /** Columnas calculadas por MariaDB (VIRTUAL/STORED/PERSISTENT GENERATED): no se escriben nunca. */
    public static function isGenerated(array $column): bool
    {
        return (bool) preg_match('/\b(virtual|stored|persistent)\b/i', (string) ($column['extra'] ?? ''));
    }

    /**
     * Decide qué escribir para un campo del formulario. Un campo vacío llega aquí como cadena vacía.
     *
     * @return array{0: bool, 1: mixed} [escribir, valor]. Si escribir es false se omite la columna
     *                                  (INSERT: se aplica su valor por defecto; UPDATE: no se toca).
     */
    public static function forWrite(array $column, string $raw, bool $inserting): array
    {
        [$base] = self::parse((string) $column['type']);
        $supported = self::isSupported($base);

        if ($raw === '') {
            if (! $supported) {
                return [false, null];
            }
            $hasDefault = ($column['default'] ?? null) !== null;

            if (self::isText($base)) {
                // Un campo enviado vacío en texto es una cadena vacía, incluso con valor por defecto.
                // Solo una columna omitida de la petición usa su valor por defecto en INSERT.
                return [true, ''];
            }
            if (! empty($column['nullable'])) {
                return [true, null];
            }
            if ($inserting && $hasDefault) {
                return [false, null];
            }

            throw new InvalidColumnValue("Columna «{$column['name']}»: no puede estar vacía.");
        }

        return [true, self::normalize($column, $raw)];
    }

    /**
     * Valida un valor no vacío y lo devuelve normalizado.
     *
     * @throws InvalidColumnValue
     */
    public static function normalize(array $column, string $raw): string|int
    {
        $name = (string) $column['name'];
        [$base, $args, $unsigned] = self::parse((string) $column['type']);

        if (! self::isSupported($base)) {
            throw new InvalidColumnValue("Columna «{$name}»: el tipo {$base} no se puede editar desde el panel.");
        }
        if (! mb_check_encoding($raw, 'UTF-8') || str_contains($raw, "\0")) {
            throw new InvalidColumnValue("Columna «{$name}»: contiene caracteres no válidos.");
        }

        return match (true) {
            in_array($base, ['bool', 'boolean'], true) || ($base === 'tinyint' && $args === '1') => self::bool($name, $raw),
            isset(self::INT_RANGES[$base]) => self::integer($name, $base, $unsigned, $raw),
            in_array($base, ['decimal', 'numeric', 'dec', 'fixed'], true) => self::decimal($name, $args, $unsigned, $raw),
            in_array($base, ['float', 'double', 'real'], true) => self::float($name, $unsigned, $raw),
            $base === 'bit' => self::bit($name, $args, $raw),
            $base === 'date' => self::date($name, $raw),
            in_array($base, ['datetime', 'timestamp'], true) => self::dateTime($name, $base, $args, $raw),
            $base === 'time' => self::time($name, $args, $raw),
            $base === 'year' => self::year($name, $raw),
            $base === 'enum' => self::enum($name, $args, $raw),
            $base === 'set' => self::set($name, $args, $raw),
            $base === 'json' => self::json($name, $raw),
            in_array($base, ['char', 'varchar'], true) => self::string($name, $args, $raw),
            default => self::textBlob($name, $base, $raw),
        };
    }

    /** @return array{0: string, 1: string|null, 2: bool} tipo base, argumentos y si es UNSIGNED. */
    private static function parse(string $type): array
    {
        if (! preg_match('/^\s*([a-z0-9]+)\s*(?:\((.*)\))?\s*([a-z ]*)$/isD', $type, $m)) {
            return ['', null, false];
        }

        return [strtolower($m[1]), ($m[2] ?? '') === '' ? null : $m[2], str_contains(strtolower($m[3] ?? ''), 'unsigned')];
    }

    private static function isText(string $base): bool
    {
        return in_array($base, ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'set'], true);
    }

    private static function isSupported(string $base): bool
    {
        return self::isText($base)
            || isset(self::INT_RANGES[$base])
            || in_array($base, ['bool', 'boolean', 'decimal', 'numeric', 'dec', 'fixed', 'float', 'double', 'real', 'bit',
                'date', 'datetime', 'timestamp', 'time', 'year', 'enum', 'json'], true);
    }

    private static function fail(string $name, string $message): never
    {
        throw new InvalidColumnValue("Columna «{$name}»: {$message}");
    }

    private static function bool(string $name, string $raw): int
    {
        return match ($raw) {
            '0' => 0,
            '1' => 1,
            default => self::fail($name, 'debe ser 0 o 1.'),
        };
    }

    private static function integer(string $name, string $base, bool $unsigned, string $raw): string
    {
        if (! preg_match('/^-?\d+$/D', $raw)) {
            self::fail($name, 'debe ser un número entero.');
        }
        [$min, $max, $maxUnsigned] = self::INT_RANGES[$base];
        [$low, $high] = $unsigned ? ['0', $maxUnsigned] : [$min, $max];

        if (self::compare($raw, $low) < 0 || self::compare($raw, $high) > 0) {
            self::fail($name, "debe estar entre {$low} y {$high}.");
        }

        return self::trimInt($raw);
    }

    private static function trimInt(string $raw): string
    {
        $negative = str_starts_with($raw, '-');
        $digits = ltrim($negative ? substr($raw, 1) : $raw, '0');

        return $digits === '' ? '0' : ($negative ? '-' : '').$digits;
    }

    /** Compara dos enteros decimales como cadenas, sin límite de tamaño. */
    private static function compare(string $a, string $b): int
    {
        $parts = static function (string $value): array {
            $negative = str_starts_with($value, '-');
            $digits = ltrim($negative ? substr($value, 1) : $value, '0');

            return $digits === '' ? [0, '0'] : [$negative ? -1 : 1, $digits];
        };
        [$signA, $digitsA] = $parts($a);
        [$signB, $digitsB] = $parts($b);

        if ($signA !== $signB) {
            return $signA <=> $signB;
        }
        $magnitude = (strlen($digitsA) <=> strlen($digitsB)) ?: (strcmp($digitsA, $digitsB) <=> 0);

        return $signA * $magnitude;
    }

    private static function decimal(string $name, ?string $args, bool $unsigned, string $raw): string
    {
        [$precision, $scale] = array_map('intval', array_pad(explode(',', $args ?? '10,0'), 2, '0'));

        if (! preg_match('/^(-?)(\d+)(?:\.(\d+))?$/D', $raw, $m)) {
            self::fail($name, 'debe ser un número decimal.');
        }
        if ($unsigned && $m[1] === '-') {
            self::fail($name, 'no puede ser negativo.');
        }
        $integerDigits = strlen(ltrim($m[2], '0'));

        if (strlen($m[3] ?? '') > $scale || $integerDigits > $precision - $scale) {
            self::fail($name, "admite como máximo {$precision} dígitos, {$scale} decimales.");
        }

        return $raw;
    }

    private static function float(string $name, bool $unsigned, string $raw): string
    {
        if (! preg_match('/^-?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/D', $raw) || ! is_finite((float) $raw)) {
            self::fail($name, 'debe ser un número válido.');
        }
        if ($unsigned && str_starts_with($raw, '-')) {
            self::fail($name, 'no puede ser negativo.');
        }

        return $raw;
    }

    private static function bit(string $name, ?string $args, string $raw): int
    {
        $width = (int) ($args ?? 1);

        if ($width > 63) {
            self::fail($name, 'las columnas BIT de más de 63 bits no se pueden editar desde el panel.');
        }
        if (! preg_match('/^[01]+$/D', $raw) || strlen($raw) > $width) {
            self::fail($name, "debe ser un valor binario de hasta {$width} bits (solo 0 y 1).");
        }

        return (int) bindec($raw);
    }

    private static function date(string $name, string $raw): string
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $raw, $m) || ! self::validDate((int) $m[1], (int) $m[2], (int) $m[3])) {
            self::fail($name, 'debe ser una fecha válida con formato AAAA-MM-DD.');
        }

        return $raw;
    }

    private static function validDate(int $year, int $month, int $day): bool
    {
        return $year >= 1000 && checkdate($month, $day, $year);
    }

    private static function dateTime(string $name, string $base, ?string $args, string $raw): string
    {
        $precision = (int) ($args ?? 0);
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,6}))?)?$/D';

        if (! preg_match($pattern, $raw, $m)
            || ! self::validDate((int) $m[1], (int) $m[2], (int) $m[3])
            || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) ($m[6] ?? 0) > 59) {
            self::fail($name, 'debe ser una fecha y hora válidas con formato AAAA-MM-DD HH:MM:SS.');
        }
        $fraction = $m[7] ?? '';
        if (strlen($fraction) > $precision) {
            self::fail($name, "admite como máximo {$precision} decimales en los segundos.");
        }

        $value = sprintf('%s-%s-%s %s:%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6] ?? '00').($fraction !== '' ? '.'.$fraction : '');

        if ($base === 'timestamp' && (substr($value, 0, 19) < '1970-01-01 00:00:01' || substr($value, 0, 19) > '2038-01-19 03:14:07')) {
            self::fail($name, 'TIMESTAMP admite de 1970-01-01 00:00:01 a 2038-01-19 03:14:07.');
        }

        return $value;
    }

    private static function time(string $name, ?string $args, string $raw): string
    {
        $precision = (int) ($args ?? 0);

        if (! preg_match('/^-?(\d{1,3}):([0-5]\d)(?::([0-5]\d)(?:\.(\d{1,6}))?)?$/D', $raw, $m) || (int) $m[1] > 838) {
            self::fail($name, 'debe ser una hora válida (HH:MM:SS, hasta 838:59:59).');
        }
        if (strlen($m[4] ?? '') > $precision) {
            self::fail($name, "admite como máximo {$precision} decimales en los segundos.");
        }

        return $raw;
    }

    private static function year(string $name, string $raw): string
    {
        if (! preg_match('/^\d{4}$/D', $raw) || ($raw !== '0000' && ((int) $raw < 1901 || (int) $raw > 2155))) {
            self::fail($name, 'debe ser un año entre 1901 y 2155.');
        }

        return $raw;
    }

    /**
     * Interpreta la lista de un ENUM/SET tal y como la devuelve DESCRIBE: valores entre comillas simples
     * separados por comas. Dentro de un valor, `''` es una comilla, y `\\`, `\'`, `\n`, `\r`, `\t`, `\0`,
     * `\Z` y `\"` son escapes. Las comas dentro de comillas forman parte del valor. Los bytes UTF-8 se
     * conservan tal cual. Si la lista está mal formada devuelve null en lugar de adivinar.
     *
     * @return list<string>|null
     */
    private static function options(?string $args): ?array
    {
        $text = (string) $args;
        $length = strlen($text);
        $options = [];
        $i = 0;

        while (true) {
            while ($i < $length && ctype_space($text[$i])) {
                $i++;
            }
            if ($i >= $length || $text[$i] !== "'") {
                return null;
            }
            $i++;

            $value = '';
            while (true) {
                if ($i >= $length) {
                    return null;
                }
                $char = $text[$i];
                if ($char === "'") {
                    if (($text[$i + 1] ?? '') === "'") {
                        $value .= "'";
                        $i += 2;
                        continue;
                    }
                    $i++;
                    break;
                }
                if ($char === '\\') {
                    $next = $text[$i + 1] ?? null;
                    if ($next === null) {
                        return null;
                    }
                    $value .= match ($next) {
                        'n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", 'Z' => "\x1A",
                        default => $next,
                    };
                    $i += 2;
                    continue;
                }
                $value .= $char;
                $i++;
            }
            $options[] = $value;

            while ($i < $length && ctype_space($text[$i])) {
                $i++;
            }
            if ($i >= $length) {
                return $options;
            }
            if ($text[$i] !== ',') {
                return null;
            }
            $i++;
        }
    }

    /** @return list<string> */
    private static function allowedOptions(string $name, ?string $args): array
    {
        return self::options($args) ?? self::fail($name, 'no se pueden interpretar los valores permitidos de la columna.');
    }

    private static function enum(string $name, ?string $args, string $raw): string
    {
        if (! in_array($raw, self::allowedOptions($name, $args), true)) {
            self::fail($name, 'no es uno de los valores permitidos.');
        }

        return $raw;
    }

    private static function set(string $name, ?string $args, string $raw): string
    {
        $allowed = self::allowedOptions($name, $args);
        $chosen = explode(',', $raw);

        if (count($chosen) !== count(array_unique($chosen)) || array_diff($chosen, $allowed) !== []) {
            self::fail($name, 'contiene valores no permitidos o repetidos.');
        }

        return $raw;
    }

    private static function json(string $name, string $raw): string
    {
        try {
            json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            self::fail($name, 'debe ser JSON válido.');
        }

        return $raw;
    }

    private static function string(string $name, ?string $args, string $raw): string
    {
        $length = (int) $args;

        if ($length > 0 && mb_strlen($raw) > $length) {
            self::fail($name, "no puede superar {$length} caracteres.");
        }

        return $raw;
    }

    private static function textBlob(string $name, string $base, string $raw): string
    {
        $limit = self::TEXT_BYTES[$base] ?? null;

        if ($limit !== null && strlen($raw) > $limit) {
            self::fail($name, "no puede superar {$limit} bytes.");
        }

        return $raw;
    }
}
