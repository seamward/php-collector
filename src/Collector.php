<?php

declare(strict_types=1);

namespace Seamward\Collector;

use Seamward\Collector\Buffer\InMemoryBuffer;
use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Configuration\DeploymentContextResolver;
use Seamward\Collector\Configuration\RedactionPolicy;
use Seamward\Collector\Envelope\EnvelopeBuilder;
use Seamward\Collector\Observation\Observation;
use Seamward\Collector\Observation\Operation;
use Seamward\Collector\Privacy\CorrelationHasher;
use Seamward\Collector\Shipping\Shipper;
use Seamward\Collector\Transport\Transport;
use Throwable;

final class Collector
{
    private int $buildErrors = 0;

    private function __construct(
        private readonly Connection $connection,
        private readonly RedactionPolicy $policy,
        private readonly EnvelopeBuilder $builder,
        private readonly Shipper $shipper,
        /** @var array<string, string> */
        private readonly array $deployment,
    ) {}

    /**
     * @param  array<string, mixed>  $deployment
     * @param  array<string, mixed>|null  $deploymentEnvironment
     */
    public static function connect(
        Connection $connection,
        Transport $transport,
        ?InMemoryBuffer $buffer = null,
        ?RedactionPolicy $policy = null,
        ?EnvelopeBuilder $builder = null,
        int $maxBatchSize = 50,
        array $deployment = [],
        ?array $deploymentEnvironment = null,
    ): self {
        $buffer ??= new InMemoryBuffer;
        if ($policy === null) {
            $policy = new RedactionPolicy(
                hashKey: CorrelationHasher::defaultKey($connection->ingestToken),
            );
        } elseif ($policy->hashKey === '') {
            $policy = new RedactionPolicy(
                version: $policy->version,
                hashKey: CorrelationHasher::defaultKey($connection->ingestToken),
                hashNamespace: $policy->hashNamespace,
                dropFields: $policy->dropFields,
                hashFields: $policy->hashFields,
            );
        }

        return new self(
            $connection,
            $policy,
            $builder ?? new EnvelopeBuilder,
            new Shipper($connection, $transport, $buffer, $maxBatchSize),
            DeploymentContextResolver::resolve($deployment, $deploymentEnvironment),
        );
    }

    public function record(Observation $observation): void
    {
        try {
            if ($observation->deployment === [] && $this->deployment !== []) {
                $observation = new Observation(
                    operation: $observation->operation,
                    statusCode: $observation->statusCode,
                    durationMs: $observation->durationMs,
                    payload: $observation->payload,
                    attempt: $observation->attempt,
                    eventType: $observation->eventType,
                    declaredContractVersion: $observation->declaredContractVersion,
                    deployment: $this->deployment,
                    correlation: $observation->correlation,
                    outcome: $observation->outcome,
                );
            }
            $this->shipper->enqueue($this->builder->build($this->connection, $observation, $this->policy));
        } catch (Throwable) {
            $this->buildErrors++;
        }
    }

    /**
     * @param  array<string, string>  $correlation
     */
    public function observeQueuePublish(
        string $queueName,
        mixed $message,
        callable $publisher,
        int $attempt = 1,
        ?string $eventType = null,
        array $correlation = [],
    ): mixed {
        return $this->observeHandler(
            Operation::queuePublish($queueName),
            $message,
            $publisher,
            202,
            $attempt,
            $eventType,
            $correlation,
        );
    }

    /**
     * @param  array<string, string>  $correlation
     */
    public function observeQueueConsumer(
        string $queueName,
        mixed $message,
        callable $consumer,
        int $attempt = 1,
        ?string $eventType = null,
        array $correlation = [],
    ): mixed {
        return $this->observeHandler(
            Operation::queueConsume($queueName),
            $message,
            $consumer,
            202,
            $attempt,
            $eventType,
            $correlation,
        );
    }

    /**
     * @param  array<string, string>  $correlation
     */
    public function observeScheduledFeed(
        string $feedName,
        string $direction,
        mixed $payload,
        callable $handler,
        int $attempt = 1,
        ?string $eventType = null,
        array $correlation = [],
    ): mixed {
        return $this->observeHandler(
            Operation::scheduledFeed($feedName, $direction),
            $payload,
            $handler,
            200,
            $attempt,
            $eventType,
            $correlation,
        );
    }

    public function flush(): void
    {
        $this->shipper->flush();
    }

    /** @return array<string, int> */
    public function stats(): array
    {
        return [...$this->shipper->stats(), 'buildErrors' => $this->buildErrors];
    }

    /**
     * @param  array<string, string>  $correlation
     */
    private function observeHandler(
        Operation $operation,
        mixed $payload,
        callable $handler,
        int $successStatus,
        int $attempt,
        ?string $eventType,
        array $correlation,
    ): mixed {
        $started = hrtime(true);

        try {
            $result = $handler($payload);
        } catch (Throwable $exception) {
            $this->record(new Observation(
                operation: $operation,
                statusCode: 500,
                durationMs: $this->elapsedMilliseconds($started),
                payload: $payload,
                attempt: $attempt,
                eventType: $eventType,
                correlation: $correlation,
                outcome: ['accepted' => false],
            ));

            throw $exception;
        }

        $disposition = $this->resultField($result, 'disposition');
        $rejected = $disposition === 'rejected';
        $resultEventType = $this->resultField($result, 'eventType');
        $resultCorrelation = $this->resultField($result, 'correlation');
        $resultOutcome = $this->resultField($result, 'outcome');
        $this->record(new Observation(
            operation: $operation,
            statusCode: $rejected ? 422 : $successStatus,
            durationMs: $this->elapsedMilliseconds($started),
            payload: $payload,
            attempt: $attempt,
            eventType: is_string($resultEventType) ? $resultEventType : $eventType,
            correlation: is_array($resultCorrelation) ? $resultCorrelation : $correlation,
            outcome: is_array($resultOutcome) ? $resultOutcome : ['accepted' => ! $rejected],
        ));

        return $result;
    }

    private function resultField(mixed $result, string $field): mixed
    {
        if (is_array($result) && array_key_exists($field, $result)) {
            return $result[$field];
        }
        if (is_object($result) && property_exists($result, $field)) {
            try {
                return $result->{$field};
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function elapsedMilliseconds(int $started): float
    {
        return round((hrtime(true) - $started) / 1_000_000, 3);
    }
}
