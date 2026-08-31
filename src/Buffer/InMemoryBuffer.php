<?php

declare(strict_types=1);

namespace Seamward\Collector\Buffer;

use InvalidArgumentException;

final class InMemoryBuffer
{
    /** @var list<array<string, mixed>> */
    private array $items = [];

    private int $dropped = 0;

    public function __construct(private readonly int $capacity = 1000)
    {
        if ($capacity < 1) {
            throw new InvalidArgumentException('Buffer capacity must be at least one.');
        }
    }

    /** @param array<string, mixed> $envelope */
    public function enqueue(array $envelope): void
    {
        if (count($this->items) >= $this->capacity) {
            array_shift($this->items);
            $this->dropped++;
        }
        $this->items[] = $envelope;
    }

    /** @return list<array<string, mixed>> */
    public function peek(int $limit): array
    {
        return array_slice($this->items, 0, $limit);
    }

    public function removeFirst(int $count): void
    {
        array_splice($this->items, 0, $count);
    }

    public function length(): int
    {
        return count($this->items);
    }

    public function dropped(): int
    {
        return $this->dropped;
    }
}
