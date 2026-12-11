<?php

namespace App\Domain\Audit;

use RuntimeException;

/** La auditoría previa no se pudo escribir: la operación sensible no debe ejecutarse. */
class AuditUnavailableException extends RuntimeException
{
}
