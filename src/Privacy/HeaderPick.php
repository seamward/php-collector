<?php

declare(strict_types=1);

namespace Seamward\Collector\Privacy;

use Throwable;

/**
 * Reads a fixed list of headers, case-insensitively. It is the shared first
 * step of every place a response header may influence an envelope: only the
 * named headers are looked at, only a short first value is kept, and nothing
 * else is copied.
 */
final class HeaderPick
{
    /**
     * @param  list<string>  $names  lower-case header names
     * @return array<string, string>
     */
    public static function pick(mixed $headers, array $names): array
    {
        if (! is_iterable($headers)) {
            return [];
        }
        $found = [];
        try {
            foreach ($headers as $name => $value) {
                if (! is_string($name)) {
                    continue;
                }
                $lower = strtolower($name);
                if (isset($found[$lower]) || ! in_array($lower, $names, true)) {
                    continue;
                }
                $first = is_array($value) ? ($value[0] ?? null) : $value;
                if (! is_string($first)) {
                    continue;
                }
                $trimmed = trim($first);
                // Longer than any date, number or version label: not read here.
                if ($trimmed !== '' && strlen($trimmed) <= 128) {
                    $found[$lower] = $trimmed;
                }
            }
        } catch (Throwable) {
            // A header bag that throws has nothing more this can use.
        }

        return $found;
    }
}
