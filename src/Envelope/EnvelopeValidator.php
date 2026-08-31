<?php

declare(strict_types=1);

namespace Seamward\Collector\Envelope;

use DateTimeImmutable;
use InvalidArgumentException;
use Seamward\Collector\Observation\OperationTarget;

final class EnvelopeValidator
{
    /** @param array<string, mixed> $envelope */
    public static function assertValid(array $envelope): void
    {
        self::keys($envelope, [
            'envelopeVersion', 'eventId', 'tenantId', 'environmentId', 'integrationId',
            'direction', 'protocol', 'occurredAt', 'operationIdentityVersion', 'correlation',
            'contract', 'transport', 'payload', 'outcome',
        ], ['deployment', 'eventType']);

        self::oneOf($envelope['envelopeVersion'], ['0.2'], 'envelopeVersion');
        self::prefixedString($envelope['eventId'], 'evt_', 'eventId');
        self::prefixedString($envelope['tenantId'], 'ten_', 'tenantId');
        self::prefixedString($envelope['environmentId'], 'env_', 'environmentId');
        self::matches($envelope['integrationId'], '/^(?:int_|sw_int_)[A-Za-z0-9_-]+$/D', 'integrationId');
        self::oneOf($envelope['direction'], ['inbound', 'outbound'], 'direction');
        self::oneOf($envelope['protocol'], ['http-webhook', 'http-api', 'scheduled-feed', 'queue'], 'protocol');
        self::dateTime($envelope['occurredAt']);

        if ($envelope['envelopeVersion'] === '0.2' && $envelope['operationIdentityVersion'] !== '1') {
            self::invalid('operationIdentityVersion');
        }

        if (array_key_exists('deployment', $envelope)) {
            self::deployment($envelope['deployment']);
        }
        if (array_key_exists('eventType', $envelope)) {
            self::boundedLabel($envelope['eventType'], 128, '/^[A-Za-z0-9._:-]+$/D', 'eventType');
        }

        self::correlation($envelope['correlation']);
        self::contract($envelope['contract']);
        self::transport($envelope['transport'], $envelope['protocol']);
        self::payload($envelope['payload']);
        self::outcome($envelope['outcome']);

        if ($envelope['envelopeVersion'] === '0.2') {
            if (($envelope['transport']['payloadLocation'] ?? null) === null) {
                self::invalid('transport.payloadLocation');
            }
            if ($envelope['transport']['statusCode'] === 0 && $envelope['outcome']['accepted'] === true) {
                self::invalid('outcome.accepted');
            }
            $keyedHashes = array_filter([
                $envelope['correlation']['sourceEventIdHash'] ?? null,
                $envelope['correlation']['idempotencyKeyHash'] ?? null,
                $envelope['outcome']['businessObjectIdHash'] ?? null,
            ], is_string(...));
            if ($keyedHashes !== [] && ! array_key_exists('hashNamespace', $envelope['correlation'])) {
                self::invalid('correlation.hashNamespace');
            }
            foreach ($keyedHashes as $hash) {
                self::matches($hash, '/^sha256:[0-9a-f]{64}$/D', 'keyed hash');
            }
        }
    }

    private static function correlation(mixed $value): void
    {
        $value = self::map($value, 'correlation');
        self::keys($value, [], ['traceId', 'sourceEventIdHash', 'idempotencyKeyHash', 'hashNamespace']);
        foreach (['traceId', 'sourceEventIdHash', 'idempotencyKeyHash'] as $key) {
            if (array_key_exists($key, $value)) {
                self::nonEmptyString($value[$key], 'correlation.'.$key);
            }
        }
        if (array_key_exists('hashNamespace', $value)) {
            self::boundedLabel(
                $value['hashNamespace'],
                64,
                '/^[A-Za-z0-9][A-Za-z0-9._:-]*$/D',
                'correlation.hashNamespace',
            );
        }
    }

    private static function contract(mixed $value): void
    {
        $value = self::map($value, 'contract');
        self::keys($value, ['observedFingerprint'], ['declaredVersion']);
        self::fingerprint($value['observedFingerprint'], 'contract.observedFingerprint');
        if (array_key_exists('declaredVersion', $value)) {
            self::nonEmptyString($value['declaredVersion'], 'contract.declaredVersion');
        }
    }

    private static function deployment(mixed $value): void
    {
        $value = self::map($value, 'deployment');
        self::keys($value, [], ['service', 'release', 'commitSha']);
        if ($value === []) {
            self::invalid('deployment');
        }
        foreach (['service', 'release'] as $key) {
            if (array_key_exists($key, $value)) {
                self::boundedLabel(
                    $value[$key],
                    128,
                    '/^[A-Za-z0-9][A-Za-z0-9._:\/+~-]*$/D',
                    'deployment.'.$key,
                );
            }
        }
        if (array_key_exists('commitSha', $value)) {
            self::matches($value['commitSha'], '/^[a-fA-F0-9]{7,64}$/D', 'deployment.commitSha');
        }
    }

    private static function transport(mixed $value, mixed $protocol): void
    {
        $value = self::map($value, 'transport');
        self::keys($value, ['method', 'routeTemplate', 'statusCode', 'durationMs', 'attempt'], ['payloadLocation']);
        self::oneOf($value['method'], ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], 'transport.method');
        if (array_key_exists('payloadLocation', $value)) {
            self::oneOf($value['payloadLocation'], ['request', 'response', 'message'], 'transport.payloadLocation');
        }
        self::operationTarget($value['routeTemplate'], $protocol);
        if (! is_int($value['statusCode'])
            || ($value['statusCode'] !== 0 && ($value['statusCode'] < 100 || $value['statusCode'] > 599))) {
            self::invalid('transport.statusCode');
        }
        if ((! is_int($value['durationMs']) && ! is_float($value['durationMs']))
            || ! is_finite((float) $value['durationMs'])
            || $value['durationMs'] < 0) {
            self::invalid('transport.durationMs');
        }
        if (! is_int($value['attempt']) || $value['attempt'] < 1 || $value['attempt'] > 2_147_483_647) {
            self::invalid('transport.attempt');
        }
    }

    private static function payload(mixed $value): void
    {
        $value = self::map($value, 'payload');
        self::keys($value, [
            'storage', 'schemaFingerprint', 'schemaShape', 'redactionPolicyVersion',
        ], ['objectRef']);
        self::oneOf($value['storage'], ['none', 'encrypted-object'], 'payload.storage');
        self::fingerprint($value['schemaFingerprint'], 'payload.schemaFingerprint');
        self::shape($value['schemaShape'], 'payload.schemaShape');
        self::nonEmptyString($value['redactionPolicyVersion'], 'payload.redactionPolicyVersion');
        if (array_key_exists('objectRef', $value)) {
            self::nonEmptyString($value['objectRef'], 'payload.objectRef');
        }
        if (($value['storage'] === 'encrypted-object') !== array_key_exists('objectRef', $value)) {
            self::invalid('payload.objectRef');
        }
    }

    private static function outcome(mixed $value): void
    {
        $value = self::map($value, 'outcome');
        self::keys($value, ['accepted'], ['businessObjectType', 'businessObjectIdHash']);
        if (! is_bool($value['accepted'])) {
            self::invalid('outcome.accepted');
        }
        foreach (['businessObjectType', 'businessObjectIdHash'] as $key) {
            if (array_key_exists($key, $value)) {
                self::nonEmptyString($value[$key], 'outcome.'.$key);
            }
        }
    }

    private static function shape(mixed $value, string $path): void
    {
        $value = self::map($value, $path);
        if (! isset($value['kind']) || ! is_string($value['kind'])) {
            self::invalid($path.'.kind');
        }
        if (in_array($value['kind'], ['null', 'boolean', 'number', 'string'], true)) {
            self::keys($value, ['kind']);

            return;
        }
        if ($value['kind'] === 'array') {
            self::keys($value, ['kind', 'items']);
            if (! is_array($value['items']) || ! array_is_list($value['items'])) {
                self::invalid($path.'.items');
            }
            foreach ($value['items'] as $index => $item) {
                self::shape($item, $path.'.items.'.$index);
            }

            return;
        }
        if ($value['kind'] === 'object') {
            self::keys($value, ['kind', 'fields']);
            $fields = self::map($value['fields'], $path.'.fields');
            foreach ($fields as $key => $field) {
                self::shape($field, $path.'.fields.'.$key);
            }

            return;
        }
        self::invalid($path.'.kind');
    }

    private static function operationTarget(mixed $value, mixed $protocol): void
    {
        if (! is_string($value) || ! is_string($protocol)) {
            self::invalid('transport.routeTemplate');
        }
        try {
            OperationTarget::normalize($value, $protocol);
        } catch (InvalidArgumentException) {
            self::invalid('transport.routeTemplate');
        }
    }

    private static function dateTime(mixed $value): void
    {
        if (! is_string($value)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$/D', $value) !== 1) {
            self::invalid('occurredAt');
        }
        try {
            new DateTimeImmutable($value);
        } catch (\Throwable) {
            self::invalid('occurredAt');
        }
        $errors = DateTimeImmutable::getLastErrors();
        if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            self::invalid('occurredAt');
        }
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  list<string>  $required
     * @param  list<string>  $optional
     */
    private static function keys(array $value, array $required, array $optional = []): void
    {
        foreach ($required as $key) {
            if (! array_key_exists($key, $value)) {
                self::invalid($key);
            }
        }
        $unexpected = array_diff(array_keys($value), [...$required, ...$optional]);
        if ($unexpected !== []) {
            self::invalid((string) reset($unexpected));
        }
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value, string $path): array
    {
        if ($value instanceof \stdClass) {
            return get_object_vars($value);
        }
        if (! is_array($value) || array_is_list($value)) {
            self::invalid($path);
        }

        return $value;
    }

    /** @param list<string> $allowed */
    private static function oneOf(mixed $value, array $allowed, string $path): void
    {
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            self::invalid($path);
        }
    }

    private static function boundedLabel(mixed $value, int $max, string $pattern, string $path): void
    {
        if (! is_string($value) || strlen($value) < 1 || strlen($value) > $max || preg_match($pattern, $value) !== 1) {
            self::invalid($path);
        }
    }

    private static function nonEmptyString(mixed $value, string $path): void
    {
        if (! is_string($value) || $value === '') {
            self::invalid($path);
        }
    }

    private static function fingerprint(mixed $value, string $path): void
    {
        if (! is_string($value) || ! str_starts_with($value, 'sha256:')) {
            self::invalid($path);
        }
    }

    private static function prefixedString(mixed $value, string $prefix, string $path): void
    {
        if (! is_string($value) || ! str_starts_with($value, $prefix)) {
            self::invalid($path);
        }
    }

    private static function matches(mixed $value, string $pattern, string $path): void
    {
        if (! is_string($value) || preg_match($pattern, $value) !== 1) {
            self::invalid($path);
        }
    }

    private static function invalid(string $path): never
    {
        throw new InvalidArgumentException('Invalid observation envelope at '.$path.'.');
    }
}
