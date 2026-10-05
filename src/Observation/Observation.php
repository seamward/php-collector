<?php

declare(strict_types=1);

namespace Seamward\Collector\Observation;

final readonly class Observation
{
    /**
     * @param  array<string, string>  $deployment
     * @param  array<string, string|int>  $correlation  traceId, sourceEventId, idempotencyKey, and sequence
     * @param  array<string, mixed>|null  $outcome
     */
    public function __construct(
        public Operation $operation,
        public int $statusCode,
        public int|float $durationMs,
        public mixed $payload,
        public int $attempt = 1,
        public ?string $eventType = null,
        public ?string $declaredContractVersion = null,
        public array $deployment = [],
        public array $correlation = [],
        public ?array $outcome = null,
        /** "unknown" (with status 0) when a response may exist but its status could not be read. */
        public ?string $statusState = null,
        /** False when no payload was examined; a null payload is then not a measured shape. */
        public bool $payloadInspected = true,
        /** Scheduled feeds only: how often a run is expected, in milliseconds. */
        public mixed $expectedIntervalMs = null,
        /**
         * The provider's response headers. Read locally for deprecation,
         * sunset, API version and rate-limit headers only; no header is
         * shipped.
         */
        public mixed $responseHeaders = null,
    ) {}

    /** @param array<string, string> $deployment */
    public function withDeployment(array $deployment): self
    {
        return new self(
            operation: $this->operation,
            statusCode: $this->statusCode,
            durationMs: $this->durationMs,
            payload: $this->payload,
            attempt: $this->attempt,
            eventType: $this->eventType,
            declaredContractVersion: $this->declaredContractVersion,
            deployment: $deployment,
            correlation: $this->correlation,
            outcome: $this->outcome,
            statusState: $this->statusState,
            payloadInspected: $this->payloadInspected,
            expectedIntervalMs: $this->expectedIntervalMs,
            responseHeaders: $this->responseHeaders,
        );
    }

    /** @param array<string, mixed> $input */
    public static function fromArray(array $input): self
    {
        return new self(
            operation: Operation::fromArray($input),
            statusCode: (int) $input['statusCode'],
            durationMs: $input['durationMs'],
            payload: $input['payload'],
            attempt: (int) ($input['attempt'] ?? 1),
            eventType: isset($input['eventType']) ? (string) $input['eventType'] : null,
            declaredContractVersion: isset($input['declaredContractVersion']) ? (string) $input['declaredContractVersion'] : null,
            deployment: $input['deployment'] ?? [],
            correlation: $input['correlation'] ?? [],
            outcome: $input['outcome'] ?? null,
            statusState: isset($input['statusState']) ? (string) $input['statusState'] : null,
            payloadInspected: (bool) ($input['payloadInspected'] ?? true),
            expectedIntervalMs: $input['expectedIntervalMs'] ?? null,
            responseHeaders: $input['responseHeaders'] ?? null,
        );
    }
}
