<?php

namespace App\Domain\Database;

use RuntimeException;

/** Una operación habría afectado a más filas de las esperadas; se ha deshecho. */
class RowGuardViolation extends RuntimeException
{
}
