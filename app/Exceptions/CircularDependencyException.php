<?php

namespace App\Exceptions;

use DomainException;

/** Thrown when a catalog dependency graph contains a cycle. */
class CircularDependencyException extends DomainException
{
    /** @param array<int,string> $cycle */
    public static function forCycle(array $cycle): self
    {
        return new self('Circular dependency detected: ' . implode(' -> ', $cycle));
    }
}
