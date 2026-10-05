<?php

declare(strict_types=1);

namespace Seamward\Collector\Privacy;

/**
 * The headers any envelope field is read from. Use it to carry response
 * headers past a boundary without carrying any other header along.
 */
final class ResponseSignalHeaders
{
    /** @return array<string, string> lower-case names */
    public static function pick(mixed $headers): array
    {
        return HeaderPick::pick($headers, [...DeprecationHeaders::HEADER_NAMES, ...RateLimitHeaders::HEADER_NAMES]);
    }

    /** Whether the headers say anything an envelope would carry. */
    public static function announces(mixed $headers): bool
    {
        return DeprecationHeaders::fromHeaders($headers) !== null
            || RateLimitHeaders::fromHeaders($headers, time()) !== null;
    }
}
