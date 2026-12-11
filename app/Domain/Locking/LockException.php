<?php

namespace App\Domain\Locking;

use RuntimeException;

/** Base de los fallos de bloqueo: quien la captura no debe continuar con la operación protegida. */
abstract class LockException extends RuntimeException
{
}
