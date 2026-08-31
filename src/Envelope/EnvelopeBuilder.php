<?php

declare(strict_types=1);

namespace Seamward\Collector\Envelope;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Configuration\RedactionPolicy;
use Seamward\Collector\Observation\Observation;
use Seamward\Collector\Observation\OperationTarget;
use Seamward\Collector\Privacy\CorrelationHasher;
use Seamward\Collector\Privacy\ShapeBuilder;

final class EnvelopeBuilder
{
    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;

    /** @var Closure(): string */
    private readonly Closure $newId;

    public function __construct(?callable $now = null, ?callable $newId = null)
    {
        $this->now = Closure::fromCallable($now ?? fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $this->newId = Closure::fromCallable($newId ?? fn (): string => bin2hex(random_bytes(16)));
    }

    /** @return array<string, mixed> */
    public function build(Connection $connection, Observation $observation, RedactionPolicy $policy): array
    {
        $this->validate($observation);
        $fingerprint = ShapeBuilder::fingerprint($observation->payload);
        $occurredAt = ($this->now)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');

        $envelope = [
            'envelopeVersion' => '0.2',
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
        $envelope['transport'] = [
            'method' => $observation->operation->method,
            'routeTemplate' => OperationTarget::normalize(
                $observation->operation->routeTemplate,
                $observation->operation->protocol,
            ),
            'payloadLocation' => $observation->operation->payloadLocation,
            'statusCode' => $observation->statusCode,
            'durationMs' => $observation->durationMs,
            'attempt' => $observation->attempt,
        ];
        $envelope['payload'] = [
            'storage' => 'none',
            'schemaFingerprint' => $fingerprint,
            'schemaShape' => ShapeBuilder::shape($observation->payload),
            'redactionPolicyVersion' => $policy->version,
        ];
        $envelope['outcome'] = $this->outcome($observation, $policy);

        EnvelopeValidator::assertValid($envelope);
        json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $envelope;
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

    /** @return array<string, string> */
    private function correlation(Observation $observation, RedactionPolicy $policy): array
    {
        $result = [];
        if (isset($observation->correlation['traceId'])) {
            $result['traceId'] = $observation->correlation['traceId'];
        }
        if (isset($observation->correlation['sourceEventId'])) {
            $result['sourceEventIdHash'] = CorrelationHasher::hash($observation->correlation['sourceEventId'], $policy->hashKey);
        }
        if (isset($observation->correlation['idempotencyKey'])) {
            $result['idempotencyKeyHash'] = CorrelationHasher::hash($observation->correlation['idempotencyKey'], $policy->hashKey);
        }
        $result['hashNamespace'] = $policy->hashNamespace ?? CorrelationHasher::namespace($policy->hashKey);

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

        return $result;
    }
}
