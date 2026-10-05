<?php

declare(strict_types=1);

namespace Seamward\Collector\Privacy;

use stdClass;

/**
 * Describes the values in a payload without keeping them: a format label from
 * a fixed list, the power of ten of a number, a length band. None can be
 * turned back into the value.
 *
 * It mirrors the Node collector exactly; the shared conformance fixtures pin
 * both. Keyed hashes of short free-form strings are produced only when the
 * caller supplies a hash function.
 */
final class ValueProfiler
{
    public const VERSION = '1';

    /** Checked in this order; the first match is the label. */
    public const FORMATS = [
        'empty', 'iso-datetime', 'iso-date', 'uuid', 'integer-string',
        'decimal-string', 'currency-code', 'email', 'url', 'other',
    ];

    /** Lower bounds of the length bands for strings and arrays. */
    public const LENGTH_BANDS = [0, 1, 2, 5, 10, 20, 50, 100, 200, 500, 1000];

    public const MAX_PATHS = 256;

    public const MAX_PATH_LENGTH = 512;

    public const MAX_DEPTH = 32;

    public const MAX_ARRAY_ITEMS = 100;

    public const MAX_NODES = 10_000;

    public const MAX_CLASSIFIED_LENGTH = 256;

    public const MAX_HASHED_LENGTH = 64;

    public const MAX_VALUE_HASHES = 20;

    public const MIN_MAGNITUDE = -9;

    public const MAX_MAGNITUDE = 18;

    /**
     * JavaScript's `\s`, spelled out so both collectors agree on what a space
     * is. Anchored with `\z`: `$` would also match before a final newline.
     */
    private const SPACE = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    public static function classify(string $value): string
    {
        if ($value === '') {
            return 'empty';
        }
        if (mb_strlen($value, 'UTF-8') > self::MAX_CLASSIFIED_LENGTH) {
            return 'other';
        }
        $patterns = [
            'iso-datetime' => '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}[T ][0-9]{2}:[0-9]{2}(?::[0-9]{2}(?:\.[0-9]{1,9})?)?(?:Z|[+-][0-9]{2}:?[0-9]{2})?\z/',
            'iso-date' => '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/',
            'uuid' => '/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/',
            'integer-string' => '/\A-?[0-9]+\z/',
            'decimal-string' => '/\A-?[0-9]+\.[0-9]+\z/',
            'currency-code' => '/\A[A-Z]{3}\z/',
            'email' => '/\A[^'.self::SPACE.'@]+@[^'.self::SPACE.'@]+\.[^'.self::SPACE.'@]+\z/u',
            'url' => '/\Ahttps?:\/\/[^'.self::SPACE.']+\z/u',
        ];
        foreach ($patterns as $format => $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return $format;
            }
        }

        return 'other';
    }

    /** The lower bound of the band a length falls in. */
    public static function lengthBand(int $length): int
    {
        $band = self::LENGTH_BANDS[0];
        foreach (self::LENGTH_BANDS as $lowerBound) {
            if ($length >= $lowerBound) {
                $band = $lowerBound;
            }
        }

        return $band;
    }

    /**
     * @param  (callable(string): bool)|null  $skipField  fields left out entirely, with everything under them
     * @param  (callable(string, string, ?string): ?string)|null  $hashValue  value, path, nearest field name
     * @return array{version: string, paths: array<string, array<string, mixed>>|stdClass, truncated?: true}
     */
    public static function profile(mixed $value, ?callable $skipField = null, ?callable $hashValue = null): array
    {
        $state = ['fields' => [], 'truncated' => false, 'nodes' => 0];
        self::walk($value, '$', 0, null, $state, $skipField, $hashValue);

        $paths = array_keys($state['fields']);
        usort($paths, self::utf16Order(...));
        $result = [];
        foreach ($paths as $path) {
            $result[$path] = self::finish($state['fields'][$path]);
        }
        $profile = [
            'version' => self::VERSION,
            // An empty map must encode as `{}`, never `[]`.
            'paths' => $result === [] ? new stdClass : $result,
        ];
        if ($state['truncated']) {
            $profile['truncated'] = true;
        }

        return $profile;
    }

    /** @param  array{fields: array<string, array<string, mixed>>, truncated: bool, nodes: int}  $state */
    private static function walk(
        mixed $node,
        string $path,
        int $depth,
        ?string $fieldKey,
        array &$state,
        ?callable $skipField,
        ?callable $hashValue,
    ): void {
        $state['nodes']++;
        if ($state['nodes'] > self::MAX_NODES || $depth > self::MAX_DEPTH) {
            $state['truncated'] = true;

            return;
        }
        if ($node === null || is_bool($node)) {
            return;
        }
        if (is_string($node)) {
            if (! self::fieldAt($path, $state)) {
                return;
            }
            $format = self::classify($node);
            $length = mb_strlen($node, 'UTF-8');
            $field = &$state['fields'][$path];
            $field['formats'][$format] = true;
            $field['stringLengths'][self::lengthBand($length)] = true;
            if ($hashValue !== null
                && ! $field['valuesOmitted']
                && ($format === 'other' || $format === 'currency-code')
                && $length <= self::MAX_HASHED_LENGTH) {
                $hash = $hashValue($node, $path, $fieldKey);
                if (is_string($hash) && $hash !== '') {
                    $field['valueHashes'][$hash] = true;
                    if (count($field['valueHashes']) > self::MAX_VALUE_HASHES) {
                        $field['valuesOmitted'] = true;
                        $field['valueHashes'] = [];
                    }
                }
            }

            return;
        }
        if (is_int($node) || is_float($node)) {
            if (! self::fieldAt($path, $state)) {
                return;
            }
            $field = &$state['fields'][$path];
            // Compared as a double, the way JavaScript reads every JSON number.
            $number = (float) $node;
            if ($number == 0.0) {
                $field['zero'] = true;

                return;
            }
            $field['magnitudes'][self::magnitude($number)] = true;
            if (floor($number) !== $number) {
                $field['fraction'] = true;
            }
            if ($number < 0) {
                $field['negative'] = true;
            }

            return;
        }
        if (is_array($node) && array_is_list($node)) {
            if (self::fieldAt($path, $state)) {
                $state['fields'][$path]['arrayLengths'][self::lengthBand(count($node))] = true;
            }
            if (count($node) > self::MAX_ARRAY_ITEMS) {
                $state['truncated'] = true;
            }
            foreach (array_slice($node, 0, self::MAX_ARRAY_ITEMS) as $item) {
                self::walk($item, $path.'[]', $depth + 1, $fieldKey, $state, $skipField, $hashValue);
            }

            return;
        }
        if ($node instanceof stdClass || is_array($node)) {
            $fields = $node instanceof stdClass ? get_object_vars($node) : $node;
            $keys = array_map(strval(...), array_keys($fields));
            // Sorted, so the same structure always keeps the same paths at a limit.
            usort($keys, self::utf16Order(...));
            foreach ($keys as $key) {
                // Skipped before it is counted: a redacted field costs no limit.
                if ($skipField !== null && $skipField($key)) {
                    continue;
                }
                self::walk($fields[$key], $path.'.'.$key, $depth + 1, $key, $state, $skipField, $hashValue);
            }
        }
    }

    /** @param  array{fields: array<string, array<string, mixed>>, truncated: bool, nodes: int}  $state */
    private static function fieldAt(string $path, array &$state): bool
    {
        if (isset($state['fields'][$path])) {
            return true;
        }
        if (count($state['fields']) >= self::MAX_PATHS || self::utf16Length($path) > self::MAX_PATH_LENGTH) {
            $state['truncated'] = true;

            return false;
        }
        $state['fields'][$path] = [
            'formats' => [],
            'stringLengths' => [],
            'valueHashes' => [],
            'valuesOmitted' => false,
            'magnitudes' => [],
            'zero' => false,
            'fraction' => false,
            'negative' => false,
            'arrayLengths' => [],
        ];

        return true;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private static function finish(array $field): array
    {
        $result = [];
        if ($field['formats'] !== []) {
            $formats = array_map(strval(...), array_keys($field['formats']));
            sort($formats, SORT_STRING);
            $result['formats'] = $formats;
        }
        if ($field['stringLengths'] !== []) {
            $result['stringLengths'] = self::sortedIntegers($field['stringLengths']);
        }
        if ($field['valuesOmitted']) {
            $result['valuesOmitted'] = true;
        } elseif ($field['valueHashes'] !== []) {
            $hashes = array_map(strval(...), array_keys($field['valueHashes']));
            sort($hashes, SORT_STRING);
            $result['valueHashes'] = $hashes;
        }
        if ($field['magnitudes'] !== []) {
            $result['magnitudes'] = self::sortedIntegers($field['magnitudes']);
        }
        foreach (['zero', 'fraction', 'negative'] as $flag) {
            if ($field[$flag]) {
                $result[$flag] = true;
            }
        }
        if ($field['arrayLengths'] !== []) {
            $result['arrayLengths'] = self::sortedIntegers($field['arrayLengths']);
        }

        return $result;
    }

    /**
     * @param  array<int|string, true>  $set
     * @return list<int>
     */
    private static function sortedIntegers(array $set): array
    {
        $values = array_map(intval(...), array_keys($set));
        sort($values, SORT_NUMERIC);

        return $values;
    }

    /** The power of ten of a non-zero number: 1050 is 3, 10.5 is 1, 0.05 is -2. */
    private static function magnitude(float $number): int
    {
        $absolute = abs($number);
        $exponent = (int) floor(log10($absolute));
        // A logarithm can land one step off at an exact power of ten.
        while ($absolute >= 10 ** ($exponent + 1)) {
            $exponent++;
        }
        while ($absolute < 10 ** $exponent) {
            $exponent--;
        }

        return max(self::MIN_MAGNITUDE, min(self::MAX_MAGNITUDE, $exponent));
    }

    /** JavaScript's default string order, which compares UTF-16 code units. */
    private static function utf16Order(string $left, string $right): int
    {
        return strcmp(
            mb_convert_encoding($left, 'UTF-16BE', 'UTF-8'),
            mb_convert_encoding($right, 'UTF-16BE', 'UTF-8'),
        );
    }

    private static function utf16Length(string $value): int
    {
        return intdiv(strlen(mb_convert_encoding($value, 'UTF-16BE', 'UTF-8')), 2);
    }
}
