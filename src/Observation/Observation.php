<?php

declare(strict_types=1);

namespace Seamward\Collector\Observation;

final readonly class Observation
{
    /**
     * @param  array<string, string>  $deployment
     * @param  array<string, string>  $correlation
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
    ) {}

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
        );
    }
}
