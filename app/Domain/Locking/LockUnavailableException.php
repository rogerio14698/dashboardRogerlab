<?php

namespace App\Domain\Locking;

/** No se puede garantizar el bloqueo (almacén no apto, tabla ausente, conexión caída…). */
class LockUnavailableException extends LockException
{
}
