<?php

declare(strict_types=1);

use Seamward\Collector\Buffer\InMemoryBuffer;
use Seamward\Collector\Collector;
use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Configuration\RedactionPolicy;
use Seamward\Collector\Envelope\EnvelopeBuilder;
use Seamward\Collector\Envelope\EnvelopeValidator;
use Seamward\Collector\Observation\CallOperation;
use Seamward\Collector\Observation\Observation;
use Seamward\Collector\Privacy\CorrelationHasher;
use Seamward\Collector\Shipping\ShippingRequest;
use Seamward\Collector\Shipping\ShippingResponse;
use Seamward\Collector\Transport\Transport;

/**
 * @param  array<string, mixed>  $outcome
 * @return array<string, mixed>
 */
function accountEnvelope(array $outcome): array
{
    return (new EnvelopeBuilder)->build(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.applications',
            'sw_ing_'.str_repeat('s', 43),
        ),
        observation: Observation::fromArray([
            'direction' => 'inbound',
            'protocol' => 'http-webhook',
            'method' => 'POST',
            'routeTemplate' => '/webhooks/applications',
            'payloadLocation' => 'request',
            'statusCode' => 202,
            'durationMs' => 12,
            'payload' => ['id' => 'x'],
            'outcome' => $outcome,
        ]),
        policy: new RedactionPolicy(version: 'pol_1', hashKey: str_repeat('k', 32)),
    );
}

final class AccountScopeTransport implements Transport
{
    public string $body = '';

    public function send(ShippingRequest $request): ShippingResponse
    {
        $this->body .= $request->body;

        return new ShippingResponse(202);
    }
}

it('sends an account reference as a keyed hash on v0.9, never the reference', function (): void {
    $envelope = accountEnvelope(['accepted' => true, 'accountRef' => 'acct_northwind_SENTINEL']);

    expect($envelope['envelopeVersion'])->toBe('0.9')
        ->and($envelope['outcome'])->toBe([
            'accepted' => true,
            'accountRefHash' => CorrelationHasher::hash('acct_northwind_SENTINEL', str_repeat('k', 32)),
        ])
        ->and(json_encode($envelope))->not->toContain('SENTINEL');
    EnvelopeValidator::assertValid($envelope);
});

it('leaves out an account reference that is not a usable string', function (mixed $accountRef): void {
    $envelope = accountEnvelope(['accepted' => true, 'accountRef' => $accountRef]);

    expect($envelope['envelopeVersion'])->toBe('0.4')
        ->and($envelope['outcome'])->toBe(['accepted' => true]);
})->with([
    'empty' => [''],
    'a number' => [42],
    'null' => [null],
    'too long' => [str_repeat('x', 513)],
]);

it('rejects the hash on an earlier version or in a non-canonical form', function (): void {
    $valid = accountEnvelope(['accepted' => true, 'accountRef' => 'acct_northwind']);
    EnvelopeValidator::assertValid($valid);

    foreach ([
        'on v0.8' => ['envelopeVersion' => '0.8'] + $valid,
        'a raw reference' => ['outcome' => ['accepted' => true, 'accountRefHash' => 'acct_northwind']] + $valid,
        'upper case' => ['outcome' => ['accepted' => true, 'accountRefHash' => 'sha256:'.str_repeat('A', 64)]] + $valid,
    ] as $name => $envelope) {
        expect(fn () => EnvelopeValidator::assertValid($envelope))
            ->toThrow(InvalidArgumentException::class, 'Invalid observation envelope', $name);
    }
});

it('hashes the account a call concerns when you name it', function (): void {
    $transport = new AccountScopeTransport;
    $collector = Collector::connect(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.applications',
            'sw_ing_'.str_repeat('s', 43),
        ),
        transport: $transport,
        buffer: new InMemoryBuffer(1000),
    );

    $collector->observeCall(
        CallOperation::http(method: 'GET', routeTemplate: '/v1/applications/{applicationId}'),
        fn () => (object) ['status' => 200],
        reference: 'app_1',
        accountRef: 'acct_northwind_SENTINEL',
    );
    $collector->flush();

    $envelope = json_decode($transport->body, true, flags: JSON_THROW_ON_ERROR)['envelopes'][0];
    expect($envelope['envelopeVersion'])->toBe('0.9')
        ->and($envelope['outcome']['accountRefHash'])->toMatch('/^sha256:[0-9a-f]{64}$/')
        ->and($transport->body)->not->toContain('SENTINEL');
});
