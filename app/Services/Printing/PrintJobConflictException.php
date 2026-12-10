<?php

namespace App\Services\Printing;

use App\Models\PrintJob;
use RuntimeException;

/**
 * Transición de estado no permitida (p. ej. confirmar como impreso un
 * trabajo que ya se informó como fallido). La API responde 409.
 */
class PrintJobConflictException extends RuntimeException
{
    public function __construct(public readonly PrintJob $job, string $message)
    {
        parent::__construct($message);
    }
}
