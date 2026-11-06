<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class AiGenerationException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $statusCode = 502,
    ) {
        parent::__construct($message, $statusCode);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}

