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
use Seamward\Collector\Privacy\RateLimitHeaders;
use Seamward\Collector\Privacy\ResponseSignalHeaders;
use Seamward\Collector\Shipping\ShippingRequest;
use Seamward\Collector\Shipping\ShippingResponse;
use Seamward\Collector\Transport\Transport;

const HEALTH_SECRET = 'sk_live_SENTINEL_do_not_ship';

/** @return array{nowMs: int, rateLimitCases: list<array<string, mixed>>} */
function healthFixture(): array
{
    $path = __DIR__.'/fixtures/collector-conformance-v0.8.json';

    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function healthEnvelope(array $overrides = []): array
{
    $now = new DateTimeImmutable('2026-08-11T12:00:00Z');

    return (new EnvelopeBuilder(now: fn (): DateTimeImmutable => $now))->build(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.tax_rates',
            'sw_ing_'.str_repeat('s', 43),
        ),
        observation: Observation::fromArray([
            'direction' => 'outbound',
            'protocol' => 'http-api',
            'method' => 'GET',
            'routeTemplate' => '/v1/tax/rates',
            'payloadLocation' => 'response',
            'statusCode' => 200,
            'durationMs' => 12,
            'payload' => ['id' => 'x'],
            ...$overrides,
        ]),
        policy: new RedactionPolicy(version: 'pol_1', hashKey: str_repeat('k', 32)),
    );
}

final class HealthTransport implements Transport
{
    public string $body = '';

    public function send(ShippingRequest $request): ShippingResponse
    {
        $this->body .= $request->body;

        return new ShippingResponse(202);
    }

    /** @return list<array<string, mixed>> */
    public function envelopes(): array
    {
        return json_decode($this->body, true, flags: JSON_THROW_ON_ERROR)['envelopes'];
    }
}

it('reads rate-limit headers as the shared fixture requires', function (array $case): void {
    $nowSeconds = intdiv(healthFixture()['nowMs'], 1000);

    expect(RateLimitHeaders::fromHeaders($case['headers'], $nowSeconds))->toEqual($case['expected']);
})->with(fn (): array => array_map(
    static fn (array $case): array => [$case],
    array_column(healthFixture()['rateLimitCases'], null, 'name'),
));

it('covers every shared rate-limit case', function (): void {
    expect(count(healthFixture()['rateLimitCases']))->toBeGreaterThan(15);
});

it('leaves out a clock-time reset when it has no clock, and reads nothing from a non-header value', function (): void {
    expect(RateLimitHeaders::fromHeaders(['x-ratelimit-reset' => '1791115290']))->toBeNull()
        ->and(RateLimitHeaders::fromHeaders(null))->toBeNull()
        ->and(RateLimitHeaders::fromHeaders('RateLimit-Limit: 5'))->toBeNull();
});

it('keeps only the meter and notice headers', function (): void {
    expect(ResponseSignalHeaders::pick([
        'Sunset' => ['Mon, 01 Mar 2027 00:00:00 GMT'],
        'RateLimit-Remaining' => '12',
        'Authorization' => 'Bearer '.HEALTH_SECRET,
        'Set-Cookie' => 'session=abcd1234',
    ]))->toBe([
        'sunset' => 'Mon, 01 Mar 2027 00:00:00 GMT',
        'ratelimit-remaining' => '12',
    ]);
});

it('carries a rate limit as whole numbers on v0.8', function (): void {
    $envelope = healthEnvelope(['responseHeaders' => [
        'RateLimit-Limit' => '5000',
        'RateLimit-Remaining' => ['4200'],
        // A clock time, 90 seconds after the builder's clock.
        'X-RateLimit-Reset' => (string) (strtotime('2026-08-11T12:00:00Z') + 90),
        'Sunset' => 'Mon, 01 Mar 2027 00:00:00 GMT',
        'Authorization' => 'Bearer '.HEALTH_SECRET,
    ]]);

    expect($envelope['envelopeVersion'])->toBe('0.8')
        ->and($envelope['transport']['rateLimit'])->toBe(['limit' => 5000, 'remaining' => 4200, 'resetSeconds' => 90])
        ->and($envelope['transport']['deprecation'])->toBe(['sunsetAt' => '2027-03-01T00:00:00.000Z'])
        ->and(json_encode($envelope))->not->toContain('SENTINEL');
    EnvelopeValidator::assertValid($envelope);
});

it('reports a webhook signature result as a boolean on v0.8', function (bool $valid): void {
    $envelope = healthEnvelope(['outcome' => ['accepted' => $valid, 'signatureValid' => $valid]]);

    expect($envelope['envelopeVersion'])->toBe('0.8')
        ->and($envelope['outcome'])->toBe(['accepted' => $valid, 'signatureValid' => $valid]);
    EnvelopeValidator::assertValid($envelope);
})->with([true, false]);

it('leaves out a signature result that is not a boolean', function (): void {
    $envelope = healthEnvelope(['outcome' => ['accepted' => true, 'signatureValid' => 'yes']]);

    expect($envelope['envelopeVersion'])->toBe('0.4')
        ->and($envelope['outcome'])->toBe(['accepted' => true]);
});

it('rejects the new fields on an earlier version or in the wrong form', function (): void {
    $valid = healthEnvelope([
        'responseHeaders' => ['RateLimit-Limit' => '60'],
        'outcome' => ['accepted' => true, 'signatureValid' => true],
    ]);
    EnvelopeValidator::assertValid($valid);

    $rateLimit = fn (array $value): array => ['transport' => ['rateLimit' => $value] + $valid['transport']] + $valid;
    $invalid = [
        'on v0.7' => ['envelopeVersion' => '0.7'] + $valid,
        'empty' => $rateLimit([]),
        'zero limit' => $rateLimit(['limit' => 0]),
        'fraction' => $rateLimit(['limit' => 1.5]),
        'negative' => $rateLimit(['remaining' => -1]),
        'text' => $rateLimit(['remaining' => '12']),
        'long wait' => $rateLimit(['resetSeconds' => 40_000_000]),
        'unknown key' => $rateLimit(['limit' => 60, 'policy' => '100;w=60']),
        'signature text' => ['outcome' => ['accepted' => true, 'signatureValid' => 'yes']] + $valid,
    ];
    foreach ($invalid as $name => $envelope) {
        expect(fn () => EnvelopeValidator::assertValid($envelope))
            ->toThrow(InvalidArgumentException::class, 'Invalid observation envelope', $name);
    }
});

it('reads a rate limit from where common clients keep response headers', function (): void {
    $transport = new HealthTransport;
    $collector = Collector::connect(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.tax_rates',
            'sw_ing_'.str_repeat('s', 43),
        ),
        transport: $transport,
        buffer: new InMemoryBuffer(1000),
    );
    $operation = CallOperation::http(method: 'GET', routeTemplate: '/v1/tax/rates');

    $collector->observeCall($operation, fn () => new class
    {
        public function getStatusCode(): int
        {
            return 200;
        }

        /** @return array<string, list<string>> */
        public function getHeaders(): array
        {
            return [
                'X-RateLimit-Limit' => ['60'],
                'X-RateLimit-Remaining' => ['7'],
                'Authorization' => ['Bearer '.HEALTH_SECRET],
            ];
        }
    });
    $collector->flush();

    $envelopes = $transport->envelopes();
    expect($envelopes[0]['envelopeVersion'])->toBe('0.8')
        ->and($envelopes[0]['transport']['rateLimit'])->toBe(['limit' => 60, 'remaining' => 7])
        ->and($transport->body)->not->toContain('SENTINEL');
});
