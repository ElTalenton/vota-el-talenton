<?php

namespace App\Voting\Admin;

use RuntimeException;

final class ArchivedResultsUnavailable extends RuntimeException
{
    public const MESSAGE = 'No hay un resultado oficial disponible para el archivo.';
}
