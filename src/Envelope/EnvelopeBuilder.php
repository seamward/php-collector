<?php

declare(strict_types=1);

namespace Seamward\Collector\Envelope;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Configuration\RedactionPolicy;
use Seamward\Collector\Configuration\ValueProfiling;
use Seamward\Collector\Observation\Observation;
use Seamward\Collector\Observation\OperationTarget;
use Seamward\Collector\Privacy\CorrelationHasher;
use Seamward\Collector\Privacy\DeprecationHeaders;
use Seamward\Collector\Privacy\RateLimitHeaders;
use Seamward\Collector\Privacy\ShapeBuilder;
use Seamward\Collector\Privacy\ValueProfiler;
use Throwable;

final class EnvelopeBuilder
{
    /** The envelope contract's upper bound: 366 days. */
    private const MAX_EXPECTED_INTERVAL_MS = 31_622_400_000;

    private const MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;

    /** @var Closure(): string */
    private readonly Closure $newId;

    public function __construct(?callable $now = null, ?callable $newId = null)
    {
        $this->now = Closure::fromCallable($now ?? fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $this->newId = Closure::fromCallable($newId ?? fn (): string => bin2hex(random_bytes(16)));
    }

    /**
     * @param  (callable(): void)|null  $onProfileError  called when a profile could not be built and was left out
     * @return array<string, mixed>
     */
    public function build(
        Connection $connection,
        Observation $observation,
        RedactionPolicy $policy,
        ?ValueProfiling $profiling = null,
        ?callable $onProfileError = null,
    ): array {
        $this->validate($observation);
        $payloadValue = $observation->payloadInspected ? $observation->payload : null;
        $fingerprint = ShapeBuilder::fingerprint($payloadValue);
        $now = ($this->now)()->setTimezone(new DateTimeZone('UTC'));
        $occurredAt = $now->format('Y-m-d\TH:i:s.v\Z');

        $valueProfile = $this->valueProfile($observation, $policy, $profiling, $onProfileError);

        $outcome = $this->outcome($observation, $policy);

        $deprecation = DeprecationHeaders::fromHeaders($observation->responseHeaders);
        $rateLimit = RateLimitHeaders::fromHeaders($observation->responseHeaders, $now->getTimestamp());

        $envelope = [
            // Each version adds to the one before, so the lowest that carries
            // what is being sent is used: v0.8 for a rate limit or a signature
            // result, v0.7 for a deprecation notice, v0.6 for an outcome
            // amount or state, v0.5 for a value profile, otherwise v0.4.
            'envelopeVersion' => match (true) {
                isset($outcome['accountRefHash']) => '0.9',
                $rateLimit !== null || isset($outcome['signatureValid']) => '0.8',
                $deprecation !== null => '0.7',
                isset($outcome['amount']) || isset($outcome['state']) => '0.6',
                $valueProfile !== null => '0.5',
                default => '0.4',
            },
            'eventId' => 'evt_'.($this->newId)(),
            'tenantId' => 'ten_authenticated',
            'environmentId' => 'env_authenticated',
            'integrationId' => $connection->integrationKey,
            'direction' => $observation->operation->direction,
            'protocol' => $observation->operation->protocol,
            'occurredAt' => $occurredAt,
            'operationIdentityVersion' => '1',
        ];

        if ($observation->deployment !== []) {
            $envelope['deployment'] = $observation->deployment;
        }
        if ($observation->eventType !== null) {
            $envelope['eventType'] = $observation->eventType;
        }

        $correlation = $this->correlation($observation, $policy);
        $envelope['correlation'] = $correlation;

        $contract = ['observedFingerprint' => $fingerprint];
        if ($observation->declaredContractVersion !== null) {
            $contract = [
                'declaredVersion' => $observation->declaredContractVersion,
                'observedFingerprint' => $fingerprint,
            ];
        }
        $envelope['contract'] = $contract;
        $transport = [
            'method' => $observation->operation->method,
            'routeTemplate' => OperationTarget::normalize(
                $observation->operation->routeTemplate,
                $observation->operation->protocol,
            ),
        ];
        $display = OperationTarget::display(
            $observation->operation->routeTemplate,
            $observation->operation->protocol,
        );
        if ($display !== null) {
            $transport['displayRouteTemplate'] = $display;
        }
        $transport['payloadLocation'] = $observation->operation->payloadLocation;
        $transport['statusCode'] = $observation->statusCode;
        if ($observation->statusState !== null) {
            $transport['statusState'] = $observation->statusState;
        }
        $transport['durationMs'] = $observation->durationMs;
        $transport['attempt'] = $observation->attempt;
        // Optional detail fails open: an unusable value is left out so it
        // costs gap detection for this event, never the observation itself.
        $interval = $observation->expectedIntervalMs;
        if ($observation->operation->protocol === 'scheduled-feed'
            && is_int($interval) && $interval >= 1 && $interval <= self::MAX_EXPECTED_INTERVAL_MS) {
            $transport['expectedIntervalMs'] = $interval;
        }
        if ($deprecation !== null) {
            $transport['deprecation'] = $deprecation;
        }
        if ($rateLimit !== null) {
            $transport['rateLimit'] = $rateLimit;
        }
        $envelope['transport'] = $transport;

        $payload = [
            'storage' => 'none',
            'schemaFingerprint' => $fingerprint,
            'schemaShape' => ShapeBuilder::shape($payloadValue),
        ];
        if (! $observation->payloadInspected) {
            // A synthetic null is not a measured shape; say so explicitly.
            $payload['schemaInspected'] = false;
        }
        if ($valueProfile !== null) {
            $payload['valueProfile'] = $valueProfile;
        }
        $payload['redactionPolicyVersion'] = $policy->version;
        $envelope['payload'] = $payload;
        $envelope['outcome'] = $outcome;

        EnvelopeValidator::assertValid($envelope);
        json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $envelope;
    }

    /**
     * Optional detail fails open: any failure here costs the profile, never
     * the observation. Fields the redaction policy names are skipped before
     * anything reads them.
     *
     * @return array<string, mixed>|null
     */
    private function valueProfile(
        Observation $observation,
        RedactionPolicy $policy,
        ?ValueProfiling $profiling,
        ?callable $onProfileError,
    ): ?array {
        if ($profiling === null || ! $profiling->enabled() || ! $observation->payloadInspected) {
            return null;
        }
        try {
            $redacted = [];
            foreach ([...$policy->dropFields, ...$policy->hashFields] as $field) {
                $redacted[strtolower($field)] = true;
            }
            $excluded = [];
            foreach ($profiling->excludeFields as $field) {
                $excluded[strtolower($field)] = true;
            }
            $hashKey = $policy->hashKey;

            return ValueProfiler::profile(
                $observation->payload,
                static fn (string $key): bool => isset($redacted[strtolower($key)]),
                $profiling->level === ValueProfiling::FULL
                    ? static fn (string $value, string $path, ?string $key): ?string => $key !== null && isset($excluded[strtolower($key)])
                        ? null
                        : CorrelationHasher::hash($value, $hashKey)
                    : null,
            );
        } catch (Throwable) {
            if ($onProfileError !== null) {
                $onProfileError();
            }

            return null;
        }
    }

    private function validate(Observation $observation): void
    {
        $operation = $observation->operation;
        if (! in_array($operation->direction, ['inbound', 'outbound'], true)) {
            throw new InvalidArgumentException('Invalid observation direction.');
        }
        if (! in_array($operation->protocol, ['http-webhook', 'http-api', 'scheduled-feed', 'queue'], true)
            || ! in_array($operation->method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)
            || ! in_array($operation->payloadLocation, ['request', 'response', 'message'], true)) {
            throw new InvalidArgumentException('Invalid operation identity.');
        }
        OperationTarget::normalize($operation->routeTemplate, $operation->protocol);
        if (($observation->statusCode !== 0 && $observation->statusCode < 100)
            || $observation->statusCode > 599
            || $observation->durationMs < 0
            || $observation->attempt < 1
            || $observation->attempt > 2_147_483_647) {
            throw new InvalidArgumentException('Invalid transport observation.');
        }
        if ($observation->eventType !== null
            && (strlen($observation->eventType) > 128
                || preg_match('/^[A-Za-z0-9._:-]+$/D', $observation->eventType) !== 1)) {
            throw new InvalidArgumentException('Event types must be bounded low-cardinality labels.');
        }
    }

    /** @return array<string, string|int> */
    private function correlation(Observation $observation, RedactionPolicy $policy): array
    {
        $result = [];
        if (isset($observation->correlation['traceId'])) {
            $result['traceId'] = (string) $observation->correlation['traceId'];
        }
        if (isset($observation->correlation['sourceEventId'])) {
            $result['sourceEventIdHash'] = CorrelationHasher::hash((string) $observation->correlation['sourceEventId'], $policy->hashKey);
        }
        if (isset($observation->correlation['idempotencyKey'])) {
            $result['idempotencyKeyHash'] = CorrelationHasher::hash((string) $observation->correlation['idempotencyKey'], $policy->hashKey);
        }
        $result['hashNamespace'] = $policy->hashNamespace ?? CorrelationHasher::namespace($policy->hashKey);
        $sequence = $observation->correlation['sequence'] ?? null;
        if (is_int($sequence) && $sequence >= 0 && $sequence <= self::MAX_SAFE_INTEGER) {
            $result['sequence'] = $sequence;
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function outcome(Observation $observation, RedactionPolicy $policy): array
    {
        $input = $observation->outcome ?? [];
        $result = ['accepted' => $input['accepted'] ?? ($observation->statusCode !== 0 && $observation->statusCode < 400)];
        if (isset($input['businessObjectType'])) {
            $result['businessObjectType'] = $input['businessObjectType'];
        }
        if (isset($input['businessObjectId'])) {
            $result['businessObjectIdHash'] = CorrelationHasher::hash((string) $input['businessObjectId'], $policy->hashKey);
        }
        // An amount or state that does not meet the envelope's format is left
        // out rather than failing the observation: reporting must never break
        // the call being observed.
        $amount = $input['amount'] ?? null;
        if (is_array($amount)
            && array_key_exists('value', $amount)
            && EnvelopeValidator::isOutcomeAmountValue($amount['value'])
            && EnvelopeValidator::isOutcomeLabel($amount['unit'] ?? null, 32)) {
            $result['amount'] = ['value' => $amount['value'], 'unit' => $amount['unit']];
        }
        if (EnvelopeValidator::isOutcomeLabel($input['state'] ?? null, 64)) {
            $result['state'] = $input['state'];
        }
        // Your own customer or account identifier, as a keyed hash only.
        $accountRef = $input['accountRef'] ?? null;
        if (is_string($accountRef) && $accountRef !== '' && strlen($accountRef) <= 512) {
            $result['accountRefHash'] = CorrelationHasher::hash($accountRef, $policy->hashKey);
        }
        // The result of your own signature check; never the signature.
        if (is_bool($input['signatureValid'] ?? null)) {
            $result['signatureValid'] = $input['signatureValid'];
        }

        return $result;
    }
}
