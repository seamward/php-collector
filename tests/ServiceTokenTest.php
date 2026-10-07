<?php

declare(strict_types=1);

use Seamward\Collector\Buffer\InMemoryBuffer;
use Seamward\Collector\Collector;
use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Observation\Observation;
use Seamward\Collector\Observation\Operation;
use Seamward\Collector\Shipping\BatchSigner;
use Seamward\Collector\Shipping\ShippingRequest;
use Seamward\Collector\Shipping\ShippingResponse;
use Seamward\Collector\Transport\Transport;

// The value @seamward/contracts pins for this id and secret, so both
// runtimes are held to one checksum.
const SERVICE_TOKEN = 'sw_svc_v1.Zk3mQ9vT2nW6.AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAb0L42iZ';

final class ServiceTokenTransport implements Transport
{
    /** @var list<ShippingRequest> */
    public array $requests = [];

    public function send(ShippingRequest $request): ShippingResponse
    {
        $this->requests[] = $request;

        return new ShippingResponse(202);
    }
}

it('accepts the token Node formats and rejects an altered one', function (string $token, bool $valid): void {
    $build = fn () => Connection::forService($token, 'paystack-webhook');
    if ($valid) {
        expect($build()->connectionName)->toBe('paystack-webhook');
    } else {
        expect($build)->toThrow(InvalidArgumentException::class, 'Invalid Seamward service ingest token.');
    }
})->with([
    'valid' => [SERVICE_TOKEN, true],
    'altered secret' => [str_replace('.AAAA', '.AAAB', SERVICE_TOKEN), false],
    'altered checksum' => [substr(SERVICE_TOKEN, 0, -1).'0', false],
    'truncated' => [substr(SERVICE_TOKEN, 0, -1), false],
    'connection token' => ['sw_ing_'.str_repeat('s', 43), false],
]);

it('rejects a connection name that is not a lowercase slug', function (string $name): void {
    expect(fn () => Connection::forService(SERVICE_TOKEN, $name))
        ->toThrow(InvalidArgumentException::class, 'Invalid Seamward connection name.');
})->with(['', 'A', 'Paystack Webhook', 'trailing-', 'two--dashes', str_repeat('x', 65)]);

it('ships with the connection name and service token instead of a Connection key', function (): void {
    $transport = new ServiceTokenTransport;
    $collector = Collector::connect(
        connection: Connection::forService(SERVICE_TOKEN, 'paystack-webhook'),
        transport: $transport,
        buffer: new InMemoryBuffer,
    );
    $collector->record(new Observation(
        operation: Operation::inboundWebhook('/webhooks/paystack'),
        statusCode: 200,
        durationMs: 12,
        payload: ['reference' => 'x'],
    ));
    $collector->flush();

    expect($transport->requests)->toHaveCount(1);
    $request = $transport->requests[0];
    expect($request->headers['Authorization'])->toBe('Bearer '.SERVICE_TOKEN)
        ->and($request->headers['X-Seamward-Connection-Name'])->toBe('paystack-webhook')
        ->and($request->headers)->not->toHaveKey('X-Seamward-Connection');
    preg_match('/^t=(\d+),/', $request->headers['X-Seamward-Signature'], $signed);
    $timestamp = $signed[1] ?? '0';
    expect($request->headers['X-Seamward-Signature'])
        ->toBe(BatchSigner::sign($request->body, SERVICE_TOKEN, (int) $timestamp));
    // The collector never learns an Integration key under a service token.
    $envelope = json_decode($request->body, true, 512, JSON_THROW_ON_ERROR)['envelopes'][0];
    expect($envelope['integrationId'])->toBe('sw_int_service_scoped_0000');
});
