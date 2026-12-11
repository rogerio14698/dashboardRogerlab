<?php

namespace App\Domain\Database;

use RuntimeException;

/** La fila a modificar no existe. */
class RowNotFound extends RuntimeException
{
}
