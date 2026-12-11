<?php

namespace App\Domain\Locking;

/** Otro proceso ya tiene el bloqueo. */
class LockBusyException extends LockException
{
}
