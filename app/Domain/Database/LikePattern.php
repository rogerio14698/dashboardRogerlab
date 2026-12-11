<?php

namespace App\Domain\Database;

/** Patrones LIKE: el término del usuario se busca de forma literal. */
final class LikePattern
{
    /** Carácter de escape. Se usa `!` (con ESCAPE '!') porque no depende del modo NO_BACKSLASH_ESCAPES. */
    public const ESCAPE = '!';

    /** `%término%` con `%`, `_` y el propio carácter de escape escapados. */
    public static function contains(string $term): string
    {
        return '%'.str_replace([self::ESCAPE, '%', '_'], [self::ESCAPE.self::ESCAPE, self::ESCAPE.'%', self::ESCAPE.'_'], $term).'%';
    }
}
