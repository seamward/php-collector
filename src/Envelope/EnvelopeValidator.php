<?php

declare(strict_types=1);

namespace Seamward\Collector\Envelope;

use DateTimeImmutable;
use InvalidArgumentException;
use Seamward\Collector\Observation\OperationTarget;
use Seamward\Collector\Privacy\ValueProfiler;

final class EnvelopeValidator
{
    /** Adds display route templates, a transport status state, sequence values, and feed intervals. */
    private const DISPLAY_VERSION = '0.4';

    /** v0.4 plus an optional value profile. */
    private const PROFILE_VERSION = '0.5';

    /** v0.5 plus an optional outcome amount and state. */
    private const OUTCOME_DETAIL_VERSION = '0.6';

    /** v0.6 plus an optional deprecation notice on the transport. */
    private const DEPRECATION_VERSION = '0.7';

    /** v0.7 plus an optional rate limit and webhook signature result. */
    private const HEALTH_VERSION = '0.8';

    /** v0.8 plus an optional keyed hash of your own account identifier. */
    private const ACCOUNT_SCOPE_VERSION = '0.9';

    /** Largest magnitude a reported amount may have; sums stay exact in a double. */
    private const OUTCOME_AMOUNT_LIMIT = 1.0e15;

    private const MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    private const MAX_EXPECTED_INTERVAL_MS = 31_622_400_000;

    /** @param array<string, mixed> $envelope */
    public static function assertValid(array $envelope): void
    {
        self::keys($envelope, [
            'envelopeVersion', 'eventId', 'tenantId', 'environmentId', 'integrationId',
            'direction', 'protocol', 'occurredAt', 'operationIdentityVersion', 'correlation',
            'contract', 'transport', 'payload', 'outcome',
        ], ['deployment', 'eventType']);

        self::oneOf(
            $envelope['envelopeVersion'],
            [
                '0.2',
                self::DISPLAY_VERSION,
                self::PROFILE_VERSION,
                self::OUTCOME_DETAIL_VERSION,
                self::DEPRECATION_VERSION,
                self::HEALTH_VERSION,
                self::ACCOUNT_SCOPE_VERSION,
            ],
            'envelopeVersion',
        );
        $accountScope = $envelope['envelopeVersion'] === self::ACCOUNT_SCOPE_VERSION;
        $health = $accountScope || $envelope['envelopeVersion'] === self::HEALTH_VERSION;
        $deprecation = $health || $envelope['envelopeVersion'] === self::DEPRECATION_VERSION;
        $outcomeDetail = $deprecation || $envelope['envelopeVersion'] === self::OUTCOME_DETAIL_VERSION;
        $profiled = $outcomeDetail || $envelope['envelopeVersion'] === self::PROFILE_VERSION;
        $display = $profiled || $envelope['envelopeVersion'] === self::DISPLAY_VERSION;
        self::prefixedString($envelope['eventId'], 'evt_', 'eventId');
        self::prefixedString($envelope['tenantId'], 'ten_', 'tenantId');
        self::prefixedString($envelope['environmentId'], 'env_', 'environmentId');
        self::matches($envelope['integrationId'], '/^(?:int_|sw_int_)[A-Za-z0-9_-]+$/D', 'integrationId');
        self::oneOf($envelope['direction'], ['inbound', 'outbound'], 'direction');
        self::oneOf($envelope['protocol'], ['http-webhook', 'http-api', 'scheduled-feed', 'queue'], 'protocol');
        self::dateTime($envelope['occurredAt']);

        if ($envelope['operationIdentityVersion'] !== '1') {
            self::invalid('operationIdentityVersion');
        }

        if (array_key_exists('deployment', $envelope)) {
            self::deployment($envelope['deployment']);
        }
        if (array_key_exists('eventType', $envelope)) {
            self::boundedLabel($envelope['eventType'], 128, '/^[A-Za-z0-9._:-]+$/D', 'eventType');
        }

        self::correlation($envelope['correlation'], $display);
        self::contract($envelope['contract']);
        self::transport($envelope['transport'], $envelope['protocol'], $display, $deprecation, $health);
        $profileHashes = self::payload($envelope['payload'], $display, $profiled);
        self::outcome($envelope['outcome'], $outcomeDetail, $health, $accountScope);

        // Both supported versions carry versioned operation identity.
        if (($envelope['transport']['payloadLocation'] ?? null) === null) {
            self::invalid('transport.payloadLocation');
        }
        // An unknown status is not evidence of failure; only a missing response is.
        if ($envelope['transport']['statusCode'] === 0
            && ($envelope['transport']['statusState'] ?? null) !== 'unknown'
            && $envelope['outcome']['accepted'] === true) {
            self::invalid('outcome.accepted');
        }
        $keyedHashes = array_filter([
            $envelope['correlation']['sourceEventIdHash'] ?? null,
            $envelope['correlation']['idempotencyKeyHash'] ?? null,
            $envelope['outcome']['businessObjectIdHash'] ?? null,
            $envelope['outcome']['accountRefHash'] ?? null,
        ], is_string(...));
        if (($keyedHashes !== [] || $profileHashes) && ! array_key_exists('hashNamespace', $envelope['correlation'])) {
            self::invalid('correlation.hashNamespace');
        }
        foreach ($keyedHashes as $hash) {
            self::matches($hash, '/^sha256:[0-9a-f]{64}$/D', 'keyed hash');
        }
    }

    private static function correlation(mixed $value, bool $display): void
    {
        $value = self::map($value, 'correlation');
        self::keys($value, [], [
            'traceId', 'sourceEventIdHash', 'idempotencyKeyHash', 'hashNamespace',
            ...($display ? ['sequence'] : []),
        ]);
        if (array_key_exists('sequence', $value)
            && (! is_int($value['sequence']) || $value['sequence'] < 0 || $value['sequence'] > self::MAX_SAFE_INTEGER)) {
            self::invalid('correlation.sequence');
        }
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

    private static function transport(mixed $value, mixed $protocol, bool $display, bool $deprecation, bool $health): void
    {
        $value = self::map($value, 'transport');
        self::keys($value, ['method', 'routeTemplate', 'statusCode', 'durationMs', 'attempt'], [
            'payloadLocation',
            ...($display ? ['displayRouteTemplate', 'statusState', 'expectedIntervalMs'] : []),
            ...($deprecation ? ['deprecation'] : []),
            ...($health ? ['rateLimit'] : []),
        ]);
        if (array_key_exists('rateLimit', $value)) {
            self::rateLimit($value['rateLimit']);
        }
        if (array_key_exists('deprecation', $value)) {
            self::deprecation($value['deprecation']);
        }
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
        if (array_key_exists('statusState', $value)) {
            self::oneOf($value['statusState'], ['known', 'no-response', 'unknown'], 'transport.statusState');
            // A known status needs an HTTP status code; the other states use 0.
            if (($value['statusState'] === 'known') === ($value['statusCode'] === 0)) {
                self::invalid('transport.statusState');
            }
        }
        if (array_key_exists('displayRouteTemplate', $value)) {
            self::displayRouteTemplate($value['displayRouteTemplate'], $value['routeTemplate'], $protocol);
        }
        if (array_key_exists('expectedIntervalMs', $value)
            && ($protocol !== 'scheduled-feed'
                || ! is_int($value['expectedIntervalMs'])
                || $value['expectedIntervalMs'] < 1
                || $value['expectedIntervalMs'] > self::MAX_EXPECTED_INTERVAL_MS)) {
            self::invalid('transport.expectedIntervalMs');
        }
    }

    /** Whole numbers in range; never a header's text. */
    private static function rateLimit(mixed $value): void
    {
        if ($value === []) {
            self::invalid('transport.rateLimit');
        }
        $value = self::map($value, 'transport.rateLimit');
        self::keys($value, [], ['limit', 'remaining', 'resetSeconds']);
        foreach (['limit' => [1, 1_000_000_000_000], 'remaining' => [0, 1_000_000_000_000], 'resetSeconds' => [0, 31_622_400]] as $field => [$minimum, $maximum]) {
            if (array_key_exists($field, $value)
                && (! is_int($value[$field]) || $value[$field] < $minimum || $value[$field] > $maximum)) {
                self::invalid('transport.rateLimit.'.$field);
            }
        }
    }

    /** Dates and one version label; never a header's text. */
    private static function deprecation(mixed $value): void
    {
        if ($value === []) {
            self::invalid('transport.deprecation');
        }
        $value = self::map($value, 'transport.deprecation');
        self::keys($value, [], ['deprecated', 'deprecatedAt', 'sunsetAt', 'apiVersion']);
        if (array_key_exists('deprecated', $value) && $value['deprecated'] !== true) {
            self::invalid('transport.deprecation.deprecated');
        }
        foreach (['deprecatedAt', 'sunsetAt'] as $field) {
            if (array_key_exists($field, $value)
                && (! is_string($value[$field])
                    || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$/D', $value[$field]) !== 1
                    || strtotime($value[$field]) === false)) {
                self::invalid('transport.deprecation.'.$field);
            }
        }
        if (array_key_exists('apiVersion', $value)) {
            self::boundedLabel(
                $value['apiVersion'],
                64,
                '/^[A-Za-z0-9][A-Za-z0-9._-]*$/D',
                'transport.deprecation.apiVersion',
            );
        }
    }

    /**
     * Accepted only in rendered `:name` form and only when it reduces to the
     * canonical route template, so it cannot introduce a different operation
     * or carry a concrete identifier.
     */
    private static function displayRouteTemplate(mixed $value, mixed $routeTemplate, mixed $protocol): void
    {
        if (! is_string($value) || ! is_string($routeTemplate)
            || ! in_array($protocol, ['http-api', 'http-webhook'], true)) {
            self::invalid('transport.displayRouteTemplate');
        }
        try {
            if (OperationTarget::normalizeDisplay($value) !== $value
                || OperationTarget::normalize($value, $protocol) !== OperationTarget::normalize($routeTemplate, $protocol)) {
                self::invalid('transport.displayRouteTemplate');
            }
        } catch (InvalidArgumentException) {
            self::invalid('transport.displayRouteTemplate');
        }
    }

    /** Returns whether the payload's value profile carries value hashes. */
    private static function payload(mixed $value, bool $display, bool $profiled): bool
    {
        $value = self::map($value, 'payload');
        self::keys($value, [
            'storage', 'schemaFingerprint', 'schemaShape', 'redactionPolicyVersion',
        ], ['objectRef', ...($display ? ['schemaInspected'] : []), ...($profiled ? ['valueProfile'] : [])]);
        if (array_key_exists('schemaInspected', $value) && ! is_bool($value['schemaInspected'])) {
            self::invalid('payload.schemaInspected');
        }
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
        if (! array_key_exists('valueProfile', $value)) {
            return false;
        }
        // A payload that was not inspected has nothing to describe.
        if (($value['schemaInspected'] ?? null) === false) {
            self::invalid('payload.valueProfile');
        }

        return self::valueProfile($value['valueProfile']);
    }

    /**
     * A profile may hold labels, bands and keyed hashes only. Anything else
     * is refused, so there is no property in which a value could travel.
     */
    private static function valueProfile(mixed $value): bool
    {
        $profile = self::map($value, 'payload.valueProfile');
        self::keys($profile, ['version', 'paths'], ['truncated']);
        if ($profile['version'] !== ValueProfiler::VERSION
            || (array_key_exists('truncated', $profile) && $profile['truncated'] !== true)) {
            self::invalid('payload.valueProfile');
        }
        $paths = $profile['paths'];
        if ($paths instanceof \stdClass) {
            $paths = get_object_vars($paths);
        }
        // An empty JSON object decodes to an empty array.
        if (! is_array($paths) || ($paths !== [] && array_is_list($paths)) || count($paths) > ValueProfiler::MAX_PATHS) {
            self::invalid('payload.valueProfile.paths');
        }
        $hashes = false;
        foreach ($paths as $path => $field) {
            $path = (string) $path;
            if (preg_match('/\A\$(?:\z|[.\[])/', $path) !== 1
                || strlen(mb_convert_encoding($path, 'UTF-16BE', 'UTF-8')) > ValueProfiler::MAX_PATH_LENGTH * 2) {
                self::invalid('payload.valueProfile.paths');
            }
            $field = self::map($field, 'payload.valueProfile.paths');
            if ($field === []) {
                self::invalid('payload.valueProfile.paths');
            }
            self::keys($field, [], [
                'formats', 'stringLengths', 'valueHashes', 'valuesOmitted',
                'magnitudes', 'zero', 'fraction', 'negative', 'arrayLengths',
            ]);
            foreach (['valuesOmitted', 'zero', 'fraction', 'negative'] as $flag) {
                if (array_key_exists($flag, $field) && $field[$flag] !== true) {
                    self::invalid('payload.valueProfile.paths');
                }
            }
            self::distinctList($field, 'formats', count(ValueProfiler::FORMATS),
                static fn (mixed $item): bool => is_string($item) && in_array($item, ValueProfiler::FORMATS, true));
            foreach (['stringLengths', 'arrayLengths'] as $key) {
                self::distinctList($field, $key, count(ValueProfiler::LENGTH_BANDS),
                    static fn (mixed $item): bool => is_int($item) && in_array($item, ValueProfiler::LENGTH_BANDS, true));
            }
            self::distinctList($field, 'magnitudes', ValueProfiler::MAX_MAGNITUDE - ValueProfiler::MIN_MAGNITUDE + 1,
                static fn (mixed $item): bool => is_int($item)
                    && $item >= ValueProfiler::MIN_MAGNITUDE && $item <= ValueProfiler::MAX_MAGNITUDE);
            self::distinctList($field, 'valueHashes', ValueProfiler::MAX_VALUE_HASHES,
                static fn (mixed $item): bool => is_string($item) && preg_match('/\Asha256:[0-9a-f]{64}\z/', $item) === 1);
            if (array_key_exists('valueHashes', $field)) {
                if (array_key_exists('valuesOmitted', $field)) {
                    self::invalid('payload.valueProfile.paths');
                }
                $hashes = true;
            }
        }

        return $hashes;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  callable(mixed): bool  $allowed
     */
    private static function distinctList(array $field, string $key, int $max, callable $allowed): void
    {
        if (! array_key_exists($key, $field)) {
            return;
        }
        $items = $field[$key];
        if (! is_array($items) || ! array_is_list($items) || $items === [] || count($items) > $max
            || count(array_unique($items, SORT_REGULAR)) !== count($items)) {
            self::invalid('payload.valueProfile.paths');
        }
        foreach ($items as $item) {
            if (! $allowed($item)) {
                self::invalid('payload.valueProfile.paths');
            }
        }
    }

    /** A finite number within the amount limit; never a numeric string. */
    public static function isOutcomeAmountValue(mixed $value): bool
    {
        return (is_int($value) || is_float($value))
            && is_finite((float) $value)
            && abs((float) $value) <= self::OUTCOME_AMOUNT_LIMIT;
    }

    /** A short label: a currency code, a unit name, or a state name. */
    public static function isOutcomeLabel(mixed $value, int $maximum): bool
    {
        return is_string($value)
            && strlen($value) <= $maximum
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $value) === 1;
    }

    private static function outcome(mixed $value, bool $outcomeDetail, bool $health, bool $accountScope): void
    {
        $value = self::map($value, 'outcome');
        self::keys(
            $value,
            ['accepted'],
            [
                'businessObjectType',
                'businessObjectIdHash',
                ...($outcomeDetail ? ['amount', 'state'] : []),
                ...($health ? ['signatureValid'] : []),
                ...($accountScope ? ['accountRefHash'] : []),
            ],
        );
        if (array_key_exists('accountRefHash', $value) && ! is_string($value['accountRefHash'])) {
            self::invalid('outcome.accountRefHash');
        }
        if (array_key_exists('signatureValid', $value) && ! is_bool($value['signatureValid'])) {
            self::invalid('outcome.signatureValid');
        }
        if (array_key_exists('amount', $value)) {
            $amount = self::map($value['amount'], 'outcome.amount');
            self::keys($amount, ['value', 'unit']);
            if (! self::isOutcomeAmountValue($amount['value'])) {
                self::invalid('outcome.amount.value');
            }
            if (! self::isOutcomeLabel($amount['unit'], 32)) {
                self::invalid('outcome.amount.unit');
            }
        }
        if (array_key_exists('state', $value) && ! self::isOutcomeLabel($value['state'], 64)) {
            self::invalid('outcome.state');
        }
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
