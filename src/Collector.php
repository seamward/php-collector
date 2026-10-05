<?php

declare(strict_types=1);

namespace Seamward\Collector;

use InvalidArgumentException;
use Seamward\Collector\Buffer\InMemoryBuffer;
use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Configuration\DeploymentContextResolver;
use Seamward\Collector\Configuration\RedactionPolicy;
use Seamward\Collector\Configuration\ValueProfiling;
use Seamward\Collector\Envelope\EnvelopeBuilder;
use Seamward\Collector\Observation\CallOperation;
use Seamward\Collector\Observation\Observation;
use Seamward\Collector\Observation\Operation;
use Seamward\Collector\Privacy\CorrelationHasher;
use Seamward\Collector\Privacy\ResponseSignalHeaders;
use Seamward\Collector\Shipping\Shipper;
use Seamward\Collector\Transport\Transport;
use Throwable;

final class Collector
{
    private int $buildErrors = 0;

    private int $extractionErrors = 0;

    private int $profileErrors = 0;

    private function __construct(
        private readonly Connection $connection,
        private readonly RedactionPolicy $policy,
        private readonly EnvelopeBuilder $builder,
        private readonly Shipper $shipper,
        /** @var array<string, string> */
        private readonly array $deployment,
        private readonly ValueProfiling $profiling,
    ) {}

    /**
     * @param  array<string, mixed>  $deployment
     * @param  array<string, mixed>|null  $deploymentEnvironment
     * @param  string  $valueProfile  "off", "structural" (the default) or "full"; see ValueProfiling
     * @param  list<string>  $valueProfileExcludeFields  with "full": field names whose values are never hashed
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
        string $valueProfile = ValueProfiling::STRUCTURAL,
        array $valueProfileExcludeFields = [],
    ): self {
        $profiling = new ValueProfiling($valueProfile, $valueProfileExcludeFields);
        // A key derived from the ingest token is one Seamward could work out,
        // because it issues the token and receives it with every request.
        if ($profiling->level === ValueProfiling::FULL && ($policy === null || $policy->hashKey === '')) {
            throw new InvalidArgumentException(
                'The "full" value profile requires your own hash key: set hashKey on the RedactionPolicy.',
            );
        }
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
            $profiling,
        );
    }

    public function record(Observation $observation): void
    {
        try {
            if ($observation->deployment === [] && $this->deployment !== []) {
                $observation = $observation->withDeployment($this->deployment);
            }
            $this->shipper->enqueue($this->builder->build(
                $this->connection,
                $observation,
                $this->policy,
                $this->profiling,
                function (): void {
                    $this->profileErrors++;
                },
            ));
        } catch (Throwable) {
            $this->buildErrors++;
        }
    }

    /**
     * @param  array<string, string|int>  $correlation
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
     * @param  array<string, string|int>  $correlation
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
     * @param  array<string, string|int>  $correlation
     */
    public function observeScheduledFeed(
        string $feedName,
        string $direction,
        mixed $payload,
        callable $handler,
        int $attempt = 1,
        ?string $eventType = null,
        array $correlation = [],
        ?int $expectedIntervalMs = null,
    ): mixed {
        return $this->observeHandler(
            Operation::scheduledFeed($feedName, $direction),
            $payload,
            $handler,
            200,
            $attempt,
            $eventType,
            $correlation,
            $expectedIntervalMs,
        );
    }

    /**
     * Observe one outgoing call made through any client, such as a provider
     * SDK. Returns the callback's own result and rethrows its own exception;
     * exactly one observation is recorded either way.
     *
     * @param  string|null  $reference  Identifier of the record involved; leaves the process only as a keyed hash.
     * @param  mixed  $requestPayload  Request value for request-side evidence; used locally, never shipped.
     * @param  array<string, string|int>  $correlation
     * @param  string|null  $accountRef  Your own identifier for the customer or account concerned; leaves the process only as a keyed hash.
     */
    public function observeCall(
        CallOperation $operation,
        callable $call,
        ?string $reference = null,
        mixed $requestPayload = null,
        int $attempt = 1,
        array $correlation = [],
        ?string $accountRef = null,
    ): mixed {
        $started = hrtime(true);

        try {
            $result = $call();
        } catch (Throwable $exception) {
            $this->recordCall(
                $operation,
                $this->evidence($operation->extractError, $exception, $this->defaultErrorEvidence(...)),
                false,
                $started,
                $reference,
                $requestPayload,
                $attempt,
                $correlation,
                $accountRef,
            );

            throw $exception;
        }

        $this->recordCall(
            $operation,
            $this->evidence($operation->extract, $result, $this->defaultResultEvidence(...)),
            true,
            $started,
            $reference,
            $requestPayload,
            $attempt,
            $correlation,
            $accountRef,
        );

        return $result;
    }

    public function flush(): void
    {
        $this->shipper->flush();
    }

    /** @return array<string, int> */
    public function stats(): array
    {
        return [
            ...$this->shipper->stats(),
            'buildErrors' => $this->buildErrors,
            'extractionErrors' => $this->extractionErrors,
            'profileErrors' => $this->profileErrors,
        ];
    }

    /**
     * @param  array<string, string|int>  $correlation
     */
    private function observeHandler(
        Operation $operation,
        mixed $payload,
        callable $handler,
        int $successStatus,
        int $attempt,
        ?string $eventType,
        array $correlation,
        ?int $expectedIntervalMs = null,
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
                expectedIntervalMs: $expectedIntervalMs,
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
            expectedIntervalMs: $expectedIntervalMs,
        ));

        return $result;
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @param  array<string, string|int>  $correlation
     */
    private function recordCall(
        CallOperation $operation,
        array $evidence,
        bool $succeeded,
        int $started,
        ?string $reference,
        mixed $requestPayload,
        int $attempt,
        array $correlation,
        ?string $accountRef = null,
    ): void {
        $statusCode = $evidence['statusCode'] ?? null;
        $statusState = null;
        if (! self::isHttpStatus($statusCode)) {
            // Never invent a status: record that it is unknown instead.
            $statusCode = 0;
            $statusState = ! $succeeded && ($evidence['noResponse'] ?? false) === true ? 'no-response' : 'unknown';
        }

        $requestSide = $operation->operation->payloadLocation === 'request';
        $inspected = $requestSide ? $requestPayload !== null : array_key_exists('payload', $evidence);
        $payload = $requestSide ? $requestPayload : ($evidence['payload'] ?? null);

        $accepted = $evidence['accepted'] ?? null;
        $outcome = [
            // A returned call with an unreadable status is still a returned call.
            'accepted' => $succeeded && (is_bool($accepted) ? $accepted : ($statusCode === 0 || $statusCode < 400)),
        ];
        if ($operation->businessObjectType !== null) {
            $outcome['businessObjectType'] = $operation->businessObjectType;
        }
        if ($reference !== null && $reference !== '') {
            $outcome['businessObjectId'] = $reference;
        }
        if ($accountRef !== null && $accountRef !== '') {
            $outcome['accountRef'] = $accountRef;
        }

        $this->record(new Observation(
            operation: $operation->operation,
            statusCode: $statusCode,
            durationMs: $this->elapsedMilliseconds($started),
            payload: $payload,
            attempt: $attempt,
            eventType: $operation->eventType,
            correlation: $correlation,
            outcome: $outcome,
            statusState: $statusState,
            payloadInspected: $inspected,
            // Only the headers an envelope field is read from go any further.
            responseHeaders: ResponseSignalHeaders::pick($evidence['headers'] ?? null),
        ));
    }

    /**
     * @param  callable(mixed): array<string, mixed>  $fallback
     * @return array<string, mixed>
     */
    private function evidence(?callable $extractor, mixed $value, callable $fallback): array
    {
        try {
            // An extractor returns null to defer to the built-in reading.
            $evidence = $extractor === null ? null : $extractor($value);
            $evidence ??= $fallback($value);

            return is_array($evidence) ? $evidence : [];
        } catch (Throwable) {
            // Fail-open: an extractor bug must never reach the host application.
            $this->extractionErrors++;

            return [];
        }
    }

    /** @return array<string, mixed> */
    private function defaultResultEvidence(mixed $result): array
    {
        $statusCode = $this->statusOf($result);

        return $this->withHeaders($statusCode === null ? [] : ['statusCode' => $statusCode], $result);
    }

    /** @return array<string, mixed> */
    private function defaultErrorEvidence(mixed $exception): array
    {
        $statusCode = $this->statusOf($exception);
        if ($statusCode !== null) {
            return $this->withHeaders(['statusCode' => $statusCode], $exception);
        }

        return is_object($exception) && is_a($exception, 'Psr\\Http\\Client\\NetworkExceptionInterface')
            ? ['noResponse' => true]
            : [];
    }

    /**
     * Where the same clients keep the response headers. A candidate is used
     * only if it announces something, so an unrelated value costs nothing.
     *
     * @param  array<string, mixed>  $evidence
     * @return array<string, mixed>
     */
    private function withHeaders(array $evidence, mixed $value): array
    {
        $response = $this->resultField($value, 'response') ?? $this->call($value, 'getResponse');
        $candidates = [
            $this->call($value, 'getHeaders'),
            $this->call($value, 'headers'),
            $this->resultField($value, 'headers'),
            $this->call($value, 'getHttpHeaders'),
            $this->call($response, 'getHeaders'),
            $this->call($response, 'headers'),
            $this->resultField($response, 'headers'),
            $this->resultField($this->call($value, 'getLastResponse'), 'headers'),
        ];
        foreach ($candidates as $candidate) {
            $picked = ResponseSignalHeaders::pick($candidate);
            if (ResponseSignalHeaders::announces($picked)) {
                return [...$evidence, 'headers' => $picked];
            }
        }

        return $evidence;
    }

    /**
     * Where common HTTP clients and provider SDKs put the response status, on
     * results and on thrown exceptions alike. Only the number is read.
     */
    private function statusOf(mixed $value): ?int
    {
        $candidates = [
            $this->directStatus($value),
            $this->call($value, 'getHttpStatus'),
            $this->directStatus($this->resultField($value, 'response')),
            $this->directStatus($this->call($value, 'getResponse')),
            $this->resultField($this->call($value, 'getLastResponse'), 'code'),
            $this->resultField($this->resultField($value, '@metadata'), 'statusCode'),
        ];
        foreach ($candidates as $candidate) {
            if (self::isHttpStatus($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function directStatus(mixed $value): ?int
    {
        $candidates = [
            $this->resultField($value, 'status'),
            $this->resultField($value, 'statusCode'),
            $this->call($value, 'getStatusCode'),
            $this->call($value, 'status'),
        ];
        foreach ($candidates as $candidate) {
            if (self::isHttpStatus($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function call(mixed $value, string $method): mixed
    {
        if (! is_object($value) || ! is_callable([$value, $method])) {
            return null;
        }
        try {
            return $value->{$method}();
        } catch (Throwable) {
            return null;
        }
    }

    /** @phpstan-assert-if-true int $value */
    private static function isHttpStatus(mixed $value): bool
    {
        return is_int($value) && $value >= 100 && $value <= 599;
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
