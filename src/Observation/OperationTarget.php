<?php

declare(strict_types=1);

namespace Seamward\Collector\Observation;

use InvalidArgumentException;

final class OperationTarget
{
    public static function normalize(string $routeTemplate, string $protocol): string
    {
        if (preg_match('//u', $routeTemplate) !== 1) {
            throw new InvalidArgumentException('Operation targets must contain valid UTF-8.');
        }
        $whitespace = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';
        $normalized = preg_replace('/^['.$whitespace.']+|['.$whitespace.']+$/u', '', $routeTemplate);
        if (! is_string($normalized)) {
            throw new InvalidArgumentException('Operation targets must contain valid UTF-8.');
        }
        $length = intdiv(strlen(mb_convert_encoding($normalized, 'UTF-16BE', 'UTF-8')), 2);
        if ($length < 1 || $length > 256) {
            throw new InvalidArgumentException('Operation targets must contain at most 256 characters.');
        }

        if (in_array($protocol, ['queue', 'scheduled-feed'], true)) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]*$/D', $normalized) !== 1) {
                throw new InvalidArgumentException('Operation targets must be bounded low-cardinality labels.');
            }

            return $normalized;
        }

        if (preg_match('/^\/[^?#\s\x00-\x1F\x7F]*$/u', $normalized) !== 1) {
            throw new InvalidArgumentException('Route templates must be bounded absolute paths.');
        }

        $segments = array_map(static function (string $segment): string {
            if (preg_match('/^:[A-Za-z_][A-Za-z0-9_]*$/D', $segment) === 1
                || preg_match('/^\{[^{}\/]+\}$/u', $segment) === 1) {
                return '{}';
            }

            return $segment;
        }, explode('/', $normalized));

        return implode('/', $segments);
    }
}
