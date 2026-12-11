<?php

namespace App\Domain\Database;

/**
 * Convierte un valor leído de la base en algo seguro de mostrar. Solo afecta a la presentación:
 * los valores recortados u opacos se marcan como `locked` para que el formulario de edición no los reenvíe.
 */
final class CellPresenter
{
    public const PREVIEW_LENGTH = 200;

    /**
     * @return array{kind: string, text: string, truncated: bool, locked: bool}
     *                                                                          kind: null | empty | text | binary
     */
    public static function present(array $column, mixed $value): array
    {
        $isBinary = ColumnType::isBinary($column) || ColumnType::isBit($column);

        if ($value === null) {
            // Un binario nunca se edita desde el formulario, ni siquiera cuando es NULL.
            return self::cell('null', '', false, $isBinary);
        }

        if ($isBinary) {
            // La consulta solo trae la longitud de los datos binarios, nunca su contenido.
            return self::cell('binary', is_numeric($value) && ! ColumnType::isBit($column) ? $value.' bytes' : (string) $value, false, true);
        }

        $text = is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($text === '') {
            return self::cell('empty', '', false, false);
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            return self::cell('binary', 'contenido no UTF-8', false, true);
        }
        if (mb_strlen($text) > self::PREVIEW_LENGTH) {
            return self::cell('text', mb_substr($text, 0, self::PREVIEW_LENGTH), true, true);
        }

        return self::cell('text', $text, false, false);
    }

    private static function cell(string $kind, string $text, bool $truncated, bool $locked): array
    {
        return ['kind' => $kind, 'text' => $text, 'truncated' => $truncated, 'locked' => $locked];
    }
}
