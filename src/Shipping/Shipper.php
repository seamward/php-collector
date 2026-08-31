<?php

declare(strict_types=1);

namespace Seamward\Collector\Shipping;

use JsonException;
use Seamward\Collector\Buffer\InMemoryBuffer;
use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Transport\Transport;
use Throwable;

final class Shipper
{
    private int $enqueued = 0;

    private int $shipped = 0;

    private int $rejected = 0;

    private int $failedBatches = 0;

    public function __construct(
        private readonly Connection $connection,
        private readonly Transport $transport,
        private readonly InMemoryBuffer $buffer,
        private readonly int $maxBatchSize = 50,
    ) {}

    /** @param array<string, mixed> $envelope */
    public function enqueue(array $envelope): void
    {
        $this->enqueued++;
        $this->buffer->enqueue($envelope);
    }

    public function flush(): void
    {
        try {
            while ($this->buffer->length() > 0) {
                $batch = $this->buffer->peek($this->maxBatchSize);
                $body = json_encode(
                    ['envelopes' => $batch],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                );
                $response = $this->transport->send(new ShippingRequest(
                    endpoint: $this->connection->endpoint,
                    headers: [
                        'Authorization' => 'Bearer '.$this->connection->ingestToken,
                        'Content-Type' => 'application/json',
                        'X-Seamward-Connection' => $this->connection->connectionKey,
                        'X-Seamward-Signature' => BatchSigner::sign($body, $this->connection->ingestToken, time()),
                    ],
                    body: $body,
                ));

                if ($response->status === 207) {
                    if (! $this->consumeMixedResponse($response, $batch)) {
                        $this->failedBatches++;

                        return;
                    }

                    continue;
                }

                if ($response->status >= 200 && $response->status < 300) {
                    $this->buffer->removeFirst(count($batch));
                    $this->shipped += count($batch);

                    continue;
                }

                if ($response->status === 409 || $response->status === 429 || $response->status >= 500) {
                    $this->failedBatches++;

                    return;
                }

                if ($response->status >= 400) {
                    $this->buffer->removeFirst(count($batch));
                    $this->rejected += count($batch);

                    continue;
                }

                $this->failedBatches++;

                return;
            }
        } catch (Throwable) {
            $this->failedBatches++;
        }
    }

    /** @return array{enqueued: int, shipped: int, rejected: int, dropped: int, failedBatches: int, queueLength: int} */
    public function stats(): array
    {
        return [
            'enqueued' => $this->enqueued,
            'shipped' => $this->shipped,
            'rejected' => $this->rejected,
            'dropped' => $this->buffer->dropped(),
            'failedBatches' => $this->failedBatches,
            'queueLength' => $this->buffer->length(),
        ];
    }

    /** @param list<array<string, mixed>> $batch */
    private function consumeMixedResponse(ShippingResponse $response, array $batch): bool
    {
        $batchCount = count($batch);
        try {
            $body = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        if (! is_array($body)
            || ! isset($body['accepted'], $body['persisted'], $body['results'])
            || ! is_int($body['accepted'])
            || ! is_int($body['persisted'])
            || $body['accepted'] < 0
            || $body['accepted'] > $batchCount
            || $body['persisted'] < 0
            || $body['persisted'] > $body['accepted']
            || ! is_array($body['results'])
            || count($body['results']) !== $batchCount) {
            return false;
        }

        $accepted = 0;
        foreach ($body['results'] as $index => $result) {
            if (! is_array($result)
                || ($result['index'] ?? null) !== $index
                || ! array_key_exists('accepted', $result)
                || ! is_bool($result['accepted'])) {
                return false;
            }

            if ($result['accepted']) {
                if (! is_string($result['eventId'] ?? null)
                    || ! is_string($batch[$index]['eventId'] ?? null)
                    || $result['eventId'] !== $batch[$index]['eventId']) {
                    return false;
                }
                $accepted++;

                continue;
            }

            if (! is_array($result['issues'] ?? null) || $result['issues'] === []) {
                return false;
            }
            foreach ($result['issues'] as $issue) {
                if (! is_string($issue) || $issue === '') {
                    return false;
                }
            }
        }

        if ($accepted !== $body['accepted']) {
            return false;
        }

        $this->buffer->removeFirst($batchCount);
        $this->shipped += $accepted;
        $this->rejected += $batchCount - $accepted;

        return true;
    }
}
