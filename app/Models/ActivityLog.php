<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Registro de auditoría de solo alta: no se permite actualizar ni borrar filas individuales desde Eloquent.
 * La purga por retención usa consultas masivas (`monitor:prune`); la protección frente a quien tenga acceso
 * directo a la base de datos requiere permisos del usuario de BD (ver docs/validacion-final.md).
 */
class ActivityLog extends Model
{
    protected $fillable = ['user_id', 'action', 'target', 'context', 'result'];

    protected function casts(): array
    {
        return ['context' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los registros de auditoría no se pueden modificar.'));
        static::deleting(fn () => throw new LogicException('Los registros de auditoría no se pueden eliminar.'));
    }
}
