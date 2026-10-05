<?php

declare(strict_types=1);

namespace Seamward\Collector\Observation;

use InvalidArgumentException;

final class OperationTarget
{
    private const WHITESPACE = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    public static function normalize(string $routeTemplate, string $protocol): string
    {
        $normalized = self::trimmed($routeTemplate);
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

    /**
     * Render an HTTP route template for display, keeping parameter names.
     * `:name` and `{name}` both become `:name`. Display metadata only: the
     * result reduces to the same canonical template and never participates
     * in operation identity.
     */
    public static function normalizeDisplay(string $routeTemplate): string
    {
        // Canonical normalization owns trimming, length, and path-safety rules.
        $trimmed = self::trimmed($routeTemplate);
        self::normalize($trimmed, 'http-api');

        $segments = array_map(static function (string $segment): string {
            if (str_starts_with($segment, ':')) {
                $name = substr($segment, 1);
            } elseif (preg_match('/^\{[^{}\/]*\}$/u', $segment) === 1) {
                $name = substr($segment, 1, -1);
            } else {
                return $segment;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $name) !== 1) {
                throw new InvalidArgumentException('Display route template parameters must have bounded identifier names.');
            }

            return ':'.$name;
        }, explode('/', $trimmed));

        return implode('/', $segments);
    }

    /**
     * The display template worth sending, or null when there is nothing
     * readable to add: a static route, an anonymous parameter, or a label.
     */
    public static function display(string $routeTemplate, string $protocol): ?string
    {
        if (! in_array($protocol, ['http-api', 'http-webhook'], true)) {
            return null;
        }
        try {
            $display = self::normalizeDisplay($routeTemplate);

            return $display === self::normalize($routeTemplate, $protocol) ? null : $display;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function trimmed(string $routeTemplate): string
    {
        if (preg_match('//u', $routeTemplate) !== 1) {
            throw new InvalidArgumentException('Operation targets must contain valid UTF-8.');
        }
        $trimmed = preg_replace('/^['.self::WHITESPACE.']+|['.self::WHITESPACE.']+$/u', '', $routeTemplate);
        if (! is_string($trimmed)) {
            throw new InvalidArgumentException('Operation targets must contain valid UTF-8.');
        }

        return $trimmed;
    }
}
