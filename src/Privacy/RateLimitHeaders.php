<?php

declare(strict_types=1);

namespace Seamward\Collector\Privacy;

/**
 * How much of a provider's allowance is left, read from response headers.
 * Like the deprecation notice, it is an allow-list twice over: only the
 * headers named here are looked at, and each is kept only when it parses to
 * a whole number in range. Nothing is carried as text.
 *
 * It follows the shared conformance fixture, so every collector agrees on
 * what a header means.
 */
final class RateLimitHeaders
{
    /** In priority order: the standard name first, then common vendor names. */
    private const LIMIT_HEADERS = ['ratelimit-limit', 'x-ratelimit-limit', 'x-rate-limit-limit'];

    private const REMAINING_HEADERS = ['ratelimit-remaining', 'x-ratelimit-remaining', 'x-rate-limit-remaining'];

    private const RESET_HEADERS = ['ratelimit-reset', 'x-ratelimit-reset', 'x-rate-limit-reset'];

    /** Every header this class reads, lower case. Nothing else is looked at. */
    public const HEADER_NAMES = [
        ...self::LIMIT_HEADERS,
        ...self::REMAINING_HEADERS,
        ...self::RESET_HEADERS,
        'ratelimit',
        'retry-after',
    ];

    /** Largest allowance or remainder kept. */
    private const MAX = 1_000_000_000_000;

    /** Longest wait kept: 366 days. */
    private const RESET_MAX_SECONDS = 31_622_400;

    /** Above this a reset is a clock time in seconds, not a wait. */
    private const EPOCH_SECONDS_FLOOR = 1_000_000_000;

    /**
     * The rate-limit numbers in a set of response headers, or null when they
     * carry none. `$nowSeconds` lets a reset given as a clock time be turned
     * into a wait; without it such a reset is left out. Never throws.
     *
     * @return array{limit?: int, remaining?: int, resetSeconds?: int}|null
     */
    public static function fromHeaders(mixed $headers, ?int $nowSeconds = null): ?array
    {
        $found = HeaderPick::pick($headers, self::HEADER_NAMES);
        if ($found === []) {
            return null;
        }
        $together = self::combined($found['ratelimit'] ?? null);
        $result = [];

        $limit = self::first($found, self::LIMIT_HEADERS, self::leading(...)) ?? ($together['limit'] ?? null);
        if ($limit !== null && $limit >= 1 && $limit <= self::MAX) {
            $result['limit'] = $limit;
        }

        $remaining = self::first($found, self::REMAINING_HEADERS, self::whole(...)) ?? ($together['remaining'] ?? null);
        if ($remaining !== null && $remaining <= self::MAX) {
            $result['remaining'] = $remaining;
        }

        $reset = self::first($found, self::RESET_HEADERS, self::whole(...))
            ?? ($together['reset'] ?? null)
            ?? self::whole($found['retry-after'] ?? null);
        if ($reset !== null && $reset >= self::EPOCH_SECONDS_FLOOR) {
            $reset = $nowSeconds === null ? null : max(0, $reset - $nowSeconds);
        }
        if ($reset !== null && $reset <= self::RESET_MAX_SECONDS) {
            $result['resetSeconds'] = $reset;
        }

        return $result === [] ? null : $result;
    }

    private static function whole(?string $text): ?int
    {
        return $text !== null && preg_match('/^\d{1,13}$/D', $text) === 1 ? (int) $text : null;
    }

    /** "100, 100;w=60" lists the limit and then its windows; the limit is first. */
    private static function leading(?string $text): ?int
    {
        return $text !== null && preg_match('/^(\d{1,13})\s*(?:[,;].*)?$/D', $text, $match) === 1
            ? (int) $match[1]
            : null;
    }

    /**
     * @param  array<string, string>  $found
     * @param  list<string>  $names
     * @param  callable(?string): ?int  $read
     */
    private static function first(array $found, array $names, callable $read): ?int
    {
        foreach ($names as $name) {
            $value = $read($found[$name] ?? null);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * "limit=100, remaining=7, reset=30" in one header.
     *
     * @return array{limit?: int, remaining?: int, reset?: int}
     */
    private static function combined(?string $text): array
    {
        $result = [];
        if ($text === null) {
            return $result;
        }
        foreach (['limit', 'remaining', 'reset'] as $key) {
            if (preg_match('/(?:^|[\s,;])'.$key.'=(\d{1,13})(?=$|[\s,;])/D', $text, $match) === 1) {
                $result[$key] = (int) $match[1];
            }
        }

        return $result;
    }
}
