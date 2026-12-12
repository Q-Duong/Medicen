<?php

namespace App\Services\Misa;

use RuntimeException;

class MisaException extends RuntimeException
{
    public function __construct(public string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
