<?php

namespace App\Domain\Cloudflare;

/**
 * Decide qué campos de un registro DNS han cambiado de verdad. Solo se usa para decidir si hay que llamar a la
 * API y qué campos enviar: el valor que se envía es siempre el escrito por el usuario, nunca el normalizado.
 *
 * Documentado por Cloudflare: los nombres de los registros se devuelven como FQDN y los nombres DNS no
 * distinguen mayúsculas. NO verificado contra la API real: la representación exacta de TXT (comillas) e IPv6
 * (forma comprimida); por eso la comparación es tolerante en esos casos y solo en la dirección segura.
 */
final class RecordComparator
{
    /**
     * @param  array<string, mixed>  $before  Registro actual devuelto por Cloudflare.
     * @param  array<string, mixed>  $payload  Valores enviados por el usuario, ya validados.
     * @return array<string, mixed> Campos de $payload con cambios semánticos reales (con su valor original).
     */
    public static function changes(array $before, array $payload, string $zoneName): array
    {
        $changes = [];
        $type = (string) ($before['type'] ?? '');

        foreach ($payload as $field => $value) {
            if ($field === 'type') {
                continue;
            }

            if (! self::equal($field, $type, $before[$field] ?? null, $value, $zoneName)) {
                $changes[$field] = $value;
            }
        }

        return $changes;
    }

    private static function equal(string $field, string $type, mixed $before, mixed $new, string $zoneName): bool
    {
        return match ($field) {
            'name' => is_string($before) && is_string($new) && self::qualify($before, $zoneName) === self::qualify($new, $zoneName),
            'content' => is_string($before) && is_string($new) && self::sameContent($type, $before, $new),
            default => $before === $new,
        };
    }

    /** `@` y las etiquetas sin punto son relativas a la zona; el resto ya es un FQDN. Siempre en minúsculas. */
    public static function qualify(string $name, string $zoneName): string
    {
        $name = strtolower(rtrim(trim($name), '.'));
        $zoneName = strtolower($zoneName);

        if ($name === '@' || $name === '') {
            return $zoneName;
        }

        return str_contains($name, '.') ? $name : $name.'.'.$zoneName;
    }

    private static function sameContent(string $type, string $before, string $new): bool
    {
        if ($before === $new) {
            return true;
        }

        return match ($type) {
            'A', 'AAAA' => self::sameIp($before, $new),
            'CNAME', 'MX' => strtolower(rtrim($before, '.')) === strtolower(rtrim($new, '.')),
            // Si la API devuelve el TXT entre comillas, el valor sin ellas es el mismo; al revés no se asume:
            // unas comillas escritas por el usuario sobre un valor sin comillas sí se envían.
            'TXT' => self::stripWrappingQuotes($before) !== $before && self::stripWrappingQuotes($before) === $new,
            default => false,
        };
    }

    private static function sameIp(string $a, string $b): bool
    {
        $binaryA = @inet_pton($a);
        $binaryB = @inet_pton($b);

        return $binaryA !== false && $binaryB !== false && $binaryA === $binaryB;
    }

    private static function stripWrappingQuotes(string $value): string
    {
        return strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"') ? substr($value, 1, -1) : $value;
    }
}
