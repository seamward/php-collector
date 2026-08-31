<?php

declare(strict_types=1);

namespace Seamward\Collector\Privacy;

use InvalidArgumentException;
use stdClass;

final class ShapeBuilder
{
    private const MAX_DEPTH = 64;

    private const MAX_NODES = 10_000;

    public static function fingerprint(mixed $value): string
    {
        return 'sha256:'.hash('sha256', self::signature($value));
    }

    public static function signature(mixed $value): string
    {
        $nodes = 0;

        return self::describe($value, 0, $nodes)['signature'];
    }

    /** @return array<string, mixed> */
    public static function shape(mixed $value): array
    {
        $nodes = 0;

        return self::describe($value, 0, $nodes)['shape'];
    }

    /** @return array{signature: string, shape: array<string, mixed>} */
    private static function describe(mixed $value, int $depth, int &$nodes): array
    {
        $nodes++;
        if ($depth > self::MAX_DEPTH || $nodes > self::MAX_NODES) {
            throw new InvalidArgumentException('Payload shape exceeds collector limits.');
        }

        if ($value === null) {
            return ['signature' => 'null', 'shape' => ['kind' => 'null']];
        }
        if (is_bool($value)) {
            return ['signature' => 'boolean', 'shape' => ['kind' => 'boolean']];
        }
        if (is_float($value) && ! is_finite($value)) {
            throw new InvalidArgumentException('Payload numbers must be finite.');
        }
        if (is_int($value) || is_float($value)) {
            return ['signature' => 'number', 'shape' => ['kind' => 'number']];
        }
        if (is_string($value)) {
            if (preg_match('//u', $value) !== 1) {
                throw new InvalidArgumentException('Payload strings must contain valid UTF-8.');
            }

            return ['signature' => 'string', 'shape' => ['kind' => 'string']];
        }
        if (is_array($value) && array_is_list($value)) {
            $descriptions = [];
            foreach ($value as $item) {
                $description = self::describe($item, $depth + 1, $nodes);
                $descriptions[$description['signature']] = $description['shape'];
            }
            ksort($descriptions, SORT_STRING);

            return [
                'signature' => '['.implode('|', array_keys($descriptions)).']',
                'shape' => ['kind' => 'array', 'items' => array_values($descriptions)],
            ];
        }
        if ($value instanceof stdClass) {
            $fields = self::objectFields($value);
            usort($fields, static fn (array $left, array $right): int => strcmp(
                mb_convert_encoding($left['key'], 'UTF-16BE', 'UTF-8'),
                mb_convert_encoding($right['key'], 'UTF-16BE', 'UTF-8'),
            ));
            $signatures = [];
            $shapeEntries = [];
            $requiresObject = false;
            foreach ($fields as $field) {
                $description = self::describe($field['value'], $depth + 1, $nodes);
                $signatures[] = $field['key'].':'.$description['signature'];
                $shapeEntries[] = ['key' => $field['key'], 'shape' => $description['shape']];
                $requiresObject = $requiresObject
                    || preg_match('/^(?:0|-?[1-9][0-9]*)$/D', $field['key']) === 1;
            }
            $shapes = [];
            if ($requiresObject || $shapeEntries === []) {
                $shapes = new stdClass;
                foreach ($shapeEntries as $entry) {
                    $shapes->{$entry['key']} = $entry['shape'];
                }
            } else {
                foreach ($shapeEntries as $entry) {
                    $shapes[$entry['key']] = $entry['shape'];
                }
            }

            return [
                'signature' => '{'.implode(',', $signatures).'}',
                'shape' => ['kind' => 'object', 'fields' => $shapes],
            ];
        }
        if (is_array($value)) {
            $fields = $value;
            foreach (array_keys($fields) as $key) {
                if (! is_string($key) || preg_match('//u', $key) !== 1) {
                    throw new InvalidArgumentException('Payload object keys must contain valid UTF-8 strings.');
                }
            }
            uksort($fields, static fn (string $left, string $right): int => strcmp(
                mb_convert_encoding($left, 'UTF-16BE', 'UTF-8'),
                mb_convert_encoding($right, 'UTF-16BE', 'UTF-8'),
            ));
            $signatures = [];
            $shapes = [];
            foreach ($fields as $key => $field) {
                $description = self::describe($field, $depth + 1, $nodes);
                $signatures[] = $key.':'.$description['signature'];
                $shapes[$key] = $description['shape'];
            }

            return [
                'signature' => '{'.implode(',', $signatures).'}',
                'shape' => ['kind' => 'object', 'fields' => $shapes],
            ];
        }

        throw new InvalidArgumentException('Payloads must contain JSON-compatible values only.');
    }

    /** @return list<array{key: string, value: mixed}> */
    private static function objectFields(stdClass $value): array
    {
        $fields = [];
        foreach (get_object_vars($value) as $key => $field) {
            $key = (string) $key;
            if (preg_match('//u', $key) !== 1) {
                throw new InvalidArgumentException('Payload object keys must contain valid UTF-8 strings.');
            }
            $fields[] = ['key' => $key, 'value' => $field];
        }

        return $fields;
    }
}
