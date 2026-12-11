<?php

namespace App\Domain\Database;

use Illuminate\Support\Facades\DB;

/**
 * Actualiza o elimina exactamente una fila identificada por una clave primaria de una sola columna.
 * Cada operación va en una transacción: comprueba que la fila existe y es única antes de escribir, y
 * si el resultado afecta a más de una fila deshace todo.
 *
 * No usa LIMIT 1: MariaDB lo admite en UPDATE/DELETE de una tabla, pero SQLite (pruebas) no, y la
 * garantía descansa en la clave única, el recuento previo bloqueado y la comprobación posterior.
 */
class RowMutator
{
    public const UPDATED = 'updated';

    public const UNCHANGED = 'unchanged';

    /**
     * @param  string  $table  Tabla ya escapada y cualificada.
     * @param  string  $primaryKey  Columna clave ya escapada.
     * @param  array<string, mixed>  $assignments  Columna ya escapada => valor.
     * @return string UPDATED o UNCHANGED (la fila existe pero ya tenía esos valores).
     */
    public function update(string $table, string $primaryKey, mixed $primaryValue, array $assignments): string
    {
        return DB::transaction(function () use ($table, $primaryKey, $primaryValue, $assignments): string {
            $this->assertExactlyOne($table, $primaryKey, $primaryValue);

            $set = implode(', ', array_map(static fn (string $column): string => $column.' = ?', array_keys($assignments)));
            $affected = DB::update(
                sprintf('UPDATE %s SET %s WHERE %s = ?', $table, $set, $primaryKey),
                [...array_values($assignments), $primaryValue],
            );

            // MariaDB devuelve 0 cuando los valores no cambian: no significa que la fila no exista.
            if ($affected > 1) {
                throw new RowGuardViolation('La actualización habría afectado a más de una fila.');
            }

            return $affected === 1 ? self::UPDATED : self::UNCHANGED;
        });
    }

    public function delete(string $table, string $primaryKey, mixed $primaryValue): void
    {
        DB::transaction(function () use ($table, $primaryKey, $primaryValue): void {
            $this->assertExactlyOne($table, $primaryKey, $primaryValue);

            $affected = DB::delete(sprintf('DELETE FROM %s WHERE %s = ?', $table, $primaryKey), [$primaryValue]);

            if ($affected !== 1) {
                throw new RowGuardViolation('La eliminación no afectó exactamente a una fila.');
            }
        });
    }

    private function assertExactlyOne(string $table, string $primaryKey, mixed $primaryValue): void
    {
        $lock = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? ' FOR UPDATE' : '';
        $count = (int) DB::selectOne(
            sprintf('SELECT COUNT(*) AS aggregate FROM %s WHERE %s = ?%s', $table, $primaryKey, $lock),
            [$primaryValue],
        )->aggregate;

        if ($count === 0) {
            throw new RowNotFound('El registro no existe.');
        }

        if ($count > 1) {
            throw new RowGuardViolation('La clave indicada identifica más de una fila.');
        }
    }
}
