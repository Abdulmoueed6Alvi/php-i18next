<?php

declare(strict_types=1);

namespace I18next;

/**
 * JavaScript's undefined: a value that is missing, as opposed to null.
 * Get the one instance with Undefined::value().
 */
final class Undefined
{
    private static ?Undefined $instance = null;

    private function __construct()
    {
    }

    public static function value(): self
    {
        return self::$instance ??= new self();
    }

    public function __toString(): string
    {
        return 'undefined';
    }
}
