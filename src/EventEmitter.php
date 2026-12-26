<?php

declare(strict_types=1);

namespace I18next;

/**
 * on / off / once / emit, like i18next's EventEmitter.
 */
class EventEmitter
{
    /** @var array<string, list<callable>> */
    private array $observers = [];

    /** Calls $listener(...$args) for each space-separated event; "*" gets ($event, ...$args). */
    public function on(string $events, callable $listener): static
    {
        foreach (explode(' ', $events) as $event) {
            if ($event !== '') {
                $this->observers[$event][] = $listener;
            }
        }
        return $this;
    }

    public function off(string $event, ?callable $listener = null): static
    {
        if ($listener === null) {
            unset($this->observers[$event]);
            return $this;
        }
        foreach ($this->observers[$event] ?? [] as $i => $l) {
            if ($l === $listener) {
                array_splice($this->observers[$event], $i, 1);
                break;
            }
        }
        return $this;
    }

    public function once(string $event, callable $listener): static
    {
        $wrapper = null;
        $wrapper = function (mixed ...$args) use ($event, $listener, &$wrapper): void {
            $this->off($event, $wrapper);
            $listener(...$args);
        };
        return $this->on($event, $wrapper);
    }

    public function emit(string $event, mixed ...$args): void
    {
        foreach ($this->observers[$event] ?? [] as $listener) {
            $listener(...$args);
        }
        foreach ($this->observers['*'] ?? [] as $listener) {
            $listener($event, ...$args);
        }
    }
}
