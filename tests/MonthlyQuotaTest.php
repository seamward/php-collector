<?php

declare(strict_types=1);

use Seamward\Collector\Buffer\InMemoryBuffer;
use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Shipping\Shipper;
use Seamward\Collector\Shipping\ShippingRequest;
use Seamward\Collector\Shipping\ShippingResponse;
use Seamward\Collector\Transport\Transport;

it('pauses monthly quota exhaustion without retaining or retrying evidence and resumes after reset', function (): void {
    $clock = strtotime('2026-09-30T23:59:00Z');
    $transport = new class implements Transport
    {
        public int $calls = 0;

        public function send(ShippingRequest $request): ShippingResponse
        {
            $this->calls++;

            return $this->calls === 1
                ? new ShippingResponse(403, '{"error":"observation_monthly_quota_exhausted","mode":"sandbox","period":"utc_calendar_month","resetAt":"2026-10-01T00:00:00.000Z","retryable":false,"batchPersisted":0}')
                : new ShippingResponse(202);
        }
    };
    $shipper = new Shipper(Connection::fromCredentials('sw_conn_v1.K7mP4xQ9vT2nW6cR.example', 'sw_ing_'.str_repeat('s', 43)), $transport, new InMemoryBuffer(100), 1, function () use (&$clock): int {
        return $clock;
    });
    $shipper->enqueue(['eventId' => 'one']);
    $shipper->enqueue(['eventId' => 'two']);
    $shipper->flush();
    $shipper->enqueue(['eventId' => 'three']);
    $shipper->flush();
    $shipper->flush();
    expect($transport->calls)->toBe(1)
        ->and($shipper->stats())->toMatchArray(['shipped' => 0, 'rejected' => 3, 'quotaRejected' => 3, 'quotaResetAtSeconds' => strtotime('2026-10-01T00:00:00Z'), 'queueLength' => 0]);
    $clock += 61;
    $shipper->enqueue(['eventId' => 'four']);
    $shipper->flush();
    expect($transport->calls)->toBe(2)->and($shipper->stats())->toMatchArray(['shipped' => 1, 'quotaResetAtSeconds' => 0]);
});
it('does not pause on an incomplete or unbounded quota response', function (): void {
    $transport = new class implements Transport
    {
        public int $calls = 0;

        public function send(ShippingRequest $request): ShippingResponse
        {
            $this->calls++;

            return new ShippingResponse(403, '{"error":"observation_monthly_quota_exhausted","resetAt":"2999-10-01T00:00:00.000Z"}');
        }
    };
    $shipper = new Shipper(Connection::fromCredentials('sw_conn_v1.K7mP4xQ9vT2nW6cR.example', 'sw_ing_'.str_repeat('s', 43)), $transport, new InMemoryBuffer(100));
    $shipper->enqueue(['eventId' => 'one']);
    $shipper->flush();
    $shipper->enqueue(['eventId' => 'two']);
    $shipper->flush();
    expect($transport->calls)->toBe(2)->and($shipper->stats())->toMatchArray(['quotaRejected' => 0, 'rejected' => 2, 'quotaResetAtSeconds' => 0]);
});
