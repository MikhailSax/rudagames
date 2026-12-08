<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class TeamNameTaken extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('Это название команды уже занято. Выберите другое.', previous: $previous);
    }
}
