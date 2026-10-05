<?php

declare(strict_types=1);

namespace Seamward\Collector\Privacy;

/**
 * What a provider announced about an operation's future, read from response
 * headers. This is the only place a header value becomes part of an envelope,
 * so it is an allow-list twice over: only the headers named here are looked
 * at, and each is kept only when it parses to a date or a short version
 * label. A value that does not parse is left out, never passed through.
 *
 * It follows the shared conformance fixture, so every collector agrees on
 * what a header means.
 */
final class DeprecationHeaders
{
    /** Headers that name the API version a call was served under, in priority order. */
    private const VERSION_HEADERS = [
        'api-version',
        'x-api-version',
        'stripe-version',
        'x-github-api-version',
        'x-shopify-api-version',
        'anthropic-version',
        'openai-version',
        'notion-version',
        'x-ms-version',
    ];

    /** Every header this class reads, lower case. Nothing else is looked at. */
    public const HEADER_NAMES = ['deprecation', 'sunset', ...self::VERSION_HEADERS];

    /** A schedule outside 2000 to 2100 is noise, not a date to plan around. */
    private const EARLIEST = 946_684_800;

    private const LATEST = 4_102_444_800;

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /**
     * The headers this class reads, copied into a plain array with lower-case
     * names. Use it to carry response headers past a boundary without
     * carrying any other header along.
     *
     * @return array<string, string>
     */
    public static function pick(mixed $headers): array
    {
        return HeaderPick::pick($headers, self::HEADER_NAMES);
    }

    /**
     * The deprecation facts in a set of response headers, or null when they
     * announce nothing. Never throws.
     *
     * @return array{deprecated?: true, deprecatedAt?: string, sunsetAt?: string, apiVersion?: string}|null
     */
    public static function fromHeaders(mixed $headers): ?array
    {
        $found = self::pick($headers);
        $result = [];

        $deprecation = $found['deprecation'] ?? null;
        if ($deprecation !== null) {
            $deprecatedAt = self::parseDate($deprecation);
            if ($deprecatedAt !== null) {
                $result['deprecated'] = true;
                $result['deprecatedAt'] = $deprecatedAt;
            } elseif ($deprecation === 'true' || $deprecation === '?1') {
                $result['deprecated'] = true;
            }
        }

        $sunset = $found['sunset'] ?? null;
        // "@seconds" is the Deprecation header's format, not the Sunset header's.
        if ($sunset !== null && ! str_starts_with($sunset, '@')) {
            $sunsetAt = self::parseDate($sunset);
            if ($sunsetAt !== null) {
                $result['sunsetAt'] = $sunsetAt;
            }
        }

        foreach (self::VERSION_HEADERS as $name) {
            $value = $found[$name] ?? null;
            if ($value !== null && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $value) === 1) {
                $result['apiVersion'] = $value;
                break;
            }
        }

        return $result === [] ? null : $result;
    }

    /** An HTTP date, an ISO date or date-time in UTC, or "@seconds". */
    private static function parseDate(string $value): ?string
    {
        if (preg_match('/^@(\d{1,12})$/D', $value, $unix) === 1) {
            return self::inRange((int) $unix[1]);
        }
        if (preg_match(
            '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun), (\d{2}) (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) (\d{4}) (\d{2}):(\d{2}):(\d{2}) GMT$/D',
            $value,
            $http,
        ) === 1) {
            return self::utc(
                (int) $http[3],
                (int) array_search($http[2], self::MONTHS, true) + 1,
                (int) $http[1],
                (int) $http[4],
                (int) $http[5],
                (int) $http[6],
            );
        }
        if (preg_match(
            '/^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,9})?Z)?$/D',
            $value,
            $iso,
        ) === 1) {
            return self::utc(
                (int) $iso[1],
                (int) $iso[2],
                (int) $iso[3],
                (int) ($iso[4] ?? 0),
                (int) ($iso[5] ?? 0),
                (int) ($iso[6] ?? 0),
            );
        }

        return null;
    }

    private static function utc(int $year, int $month, int $day, int $hour, int $minute, int $second): ?string
    {
        // Reject a day the calendar does not have, such as 31 February.
        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 60) {
            return null;
        }
        $timestamp = gmmktime($hour, $minute, $second, $month, $day, $year);

        return $timestamp === false ? null : self::inRange($timestamp);
    }

    private static function inRange(int $timestamp): ?string
    {
        return $timestamp >= self::EARLIEST && $timestamp < self::LATEST
            ? gmdate('Y-m-d\TH:i:s', $timestamp).'.000Z'
            : null;
    }
}
