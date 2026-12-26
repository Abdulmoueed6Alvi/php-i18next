<?php

declare(strict_types=1);

namespace I18next;

/**
 * i18next's log and warning lines, written when debug is on.
 *
 * Forwards to the `logger` option: any object with info(), warning() and
 * error() methods (a PSR-3 logger works), or a callable($level, $message).
 * Without one, lines go to PHP's error_log().
 */
final class Logger
{
    /** @var array<string, bool> */
    private array $seen = [];

    public function __construct(private mixed $output = null, public bool $debug = false, public string $prefix = 'i18next:')
    {
    }

    public function log(mixed ...$args): void
    {
        $this->forward('info', $args, true);
    }

    public function warn(mixed ...$args): void
    {
        $this->forward('warning', $args, true);
    }

    public function error(mixed ...$args): void
    {
        $this->forward('error', $args, false);
    }

    public function once(string $key, string $level, mixed ...$args): void
    {
        if (!$this->debug || isset($this->seen[$key]) || count($this->seen) >= 1000) {
            return;
        }
        $this->seen[$key] = true;
        $this->{$level}(...$args);
    }

    public function create(string $name): self
    {
        return new self($this->output, $this->debug, "{$this->prefix}:$name:");
    }

    /** @param array<mixed> $args */
    private function forward(string $level, array $args, bool $debugOnly): void
    {
        if ($debugOnly && !$this->debug) {
            return;
        }
        $parts = [];
        foreach ($args as $a) {
            $parts[] = is_string($a) ? (string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $a) : Js::toJson($a);
        }
        $message = $this->prefix . ' ' . implode(' ', $parts);
        $out = $this->output;
        if (is_object($out) && method_exists($out, $level)) {
            $out->{$level}($message);
        } elseif (is_callable($out)) {
            $out($level, $message);
        } else {
            error_log($message);
        }
    }
}
