<?php

namespace App\Domain\Database;

use InvalidArgumentException;

/** Un valor no es válido para el tipo de su columna. El mensaje es seguro para mostrarlo al usuario. */
class InvalidColumnValue extends InvalidArgumentException
{
}
