<?php

declare(strict_types=1);

namespace Seamward\Collector\Privacy;

use Seamward\Collector\Configuration\RedactionPolicy;

final class Redactor
{
    private const ALWAYS_DROPPED_HEADERS = [
        'authorization',
        'proxy-authorization',
        'cookie',
        'set-cookie',
        'x-api-key',
    ];

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    public static function headers(array $headers, RedactionPolicy $policy): array
    {
        $dropped = array_fill_keys([
            ...self::ALWAYS_DROPPED_HEADERS,
            ...array_map(strtolower(...), $policy->dropFields),
        ], true);

        return array_filter(
            $headers,
            fn (string $name): bool => ! isset($dropped[strtolower($name)]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    public static function payload(mixed $value, RedactionPolicy $policy): mixed
    {
        $drop = array_fill_keys(array_map(strtolower(...), $policy->dropFields), true);
        $hash = array_fill_keys(array_map(strtolower(...), $policy->hashFields), true);

        return self::walk($value, $policy->hashKey, $drop, $hash);
    }

    /**
     * @param  array<string, true>  $drop
     * @param  array<string, true>  $hash
     */
    private static function walk(mixed $value, string $hashKey, array $drop, array $hash): mixed
    {
        if (is_object($value)) {
            $output = new \stdClass;
            foreach (get_object_vars($value) as $key => $child) {
                $normalized = strtolower($key);
                if (isset($drop[$normalized])) {
                    continue;
                }
                $output->{$key} = isset($hash[$normalized])
                    ? CorrelationHasher::hash(self::stringValue($child), $hashKey)
                    : self::walk($child, $hashKey, $drop, $hash);
            }

            return $output;
        }

        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(
                fn (mixed $child): mixed => self::walk($child, $hashKey, $drop, $hash),
                $value,
            );
        }

        $output = [];
        foreach ($value as $key => $child) {
            $normalized = strtolower((string) $key);
            if (isset($drop[$normalized])) {
                continue;
            }
            $output[$key] = isset($hash[$normalized])
                ? CorrelationHasher::hash(self::stringValue($child), $hashKey)
                : self::walk($child, $hashKey, $drop, $hash);
        }

        return $output;
    }

    private static function stringValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}
