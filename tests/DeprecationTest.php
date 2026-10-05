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
use Seamward\Collector\Privacy\DeprecationHeaders;
use Seamward\Collector\Shipping\ShippingRequest;
use Seamward\Collector\Shipping\ShippingResponse;
use Seamward\Collector\Transport\Transport;

const DEPRECATION_SECRET = 'sk_live_SENTINEL_do_not_ship';
const DEPRECATION_SUNSET = 'Mon, 01 Mar 2027 00:00:00 GMT';

/** @return list<array<string, mixed>> */
function deprecationCases(): array
{
    $path = __DIR__.'/fixtures/collector-conformance-v0.7.json';

    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['deprecationCases'];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function envelopeWithHeaders(mixed $headers, array $overrides = []): array
{
    return (new EnvelopeBuilder)->build(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.charges',
            'sw_ing_'.str_repeat('s', 43),
        ),
        observation: Observation::fromArray([
            'direction' => 'outbound',
            'protocol' => 'http-api',
            'method' => 'GET',
            'routeTemplate' => '/v1/charges/{chargeId}',
            'payloadLocation' => 'response',
            'statusCode' => 200,
            'durationMs' => 12,
            'payload' => ['id' => 'x'],
            'responseHeaders' => $headers,
            ...$overrides,
        ]),
        policy: new RedactionPolicy(version: 'pol_1', hashKey: str_repeat('k', 32)),
    );
}

final class DeprecationTransport implements Transport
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

it('reads deprecation headers as the shared fixture requires', function (array $case): void {
    expect(DeprecationHeaders::fromHeaders($case['headers']))->toEqual($case['expected']);
})->with(fn (): array => array_map(
    static fn (array $case): array => [$case],
    array_column(deprecationCases(), null, 'name'),
));

it('covers every shared deprecation case', function (): void {
    expect(count(deprecationCases()))->toBeGreaterThan(20);
});

it('reads nothing from a value that is not a set of headers', function (): void {
    expect(DeprecationHeaders::fromHeaders(null))->toBeNull()
        ->and(DeprecationHeaders::fromHeaders('Sunset: tomorrow'))->toBeNull()
        ->and(DeprecationHeaders::fromHeaders([]))->toBeNull()
        ->and(DeprecationHeaders::pick(['Authorization' => 'Bearer x']))->toBe([]);
});

it('keeps only the headers it reads, with lower-case names', function (): void {
    expect(DeprecationHeaders::pick(new ArrayIterator([
        'Sunset' => [DEPRECATION_SUNSET],
        'Stripe-Version' => '2026-10-28.acacia',
        'Authorization' => 'Bearer '.DEPRECATION_SECRET,
    ])))->toBe([
        'sunset' => DEPRECATION_SUNSET,
        'stripe-version' => '2026-10-28.acacia',
    ]);
});

it('carries a deprecation notice as dates and a version on v0.7', function (): void {
    $envelope = envelopeWithHeaders([
        'Deprecation' => '@1798761600',
        'Sunset' => [DEPRECATION_SUNSET],
        'Stripe-Version' => '2026-10-28.acacia',
        'Authorization' => 'Bearer '.DEPRECATION_SECRET,
    ], ['outcome' => ['accepted' => true, 'amount' => ['value' => 5, 'unit' => 'GBP']]]);

    expect($envelope['envelopeVersion'])->toBe('0.7')
        ->and($envelope['transport']['deprecation'])->toBe([
            'deprecated' => true,
            'deprecatedAt' => '2027-01-01T00:00:00.000Z',
            'sunsetAt' => '2027-03-01T00:00:00.000Z',
            'apiVersion' => '2026-10-28.acacia',
        ])
        ->and($envelope['outcome']['amount'])->toBe(['value' => 5, 'unit' => 'GBP'])
        ->and(json_encode($envelope))->not->toContain('SENTINEL');
    EnvelopeValidator::assertValid($envelope);
});

it('stays on the earlier version when the headers announce nothing', function (mixed $headers): void {
    $envelope = envelopeWithHeaders($headers);

    expect($envelope['envelopeVersion'])->toBe('0.4')
        ->and($envelope['transport'])->not->toHaveKey('deprecation');
})->with([
    'none' => [null],
    'empty' => [[]],
    'unrelated' => [['Content-Type' => 'application/json', 'Sunset' => 'soon']],
    'not headers' => ['Sunset: soon'],
]);

it('rejects a deprecation on an earlier version or in the wrong form', function (): void {
    $valid = envelopeWithHeaders(['Sunset' => DEPRECATION_SUNSET]);
    EnvelopeValidator::assertValid($valid);

    $invalid = [
        'on v0.6' => ['envelopeVersion' => '0.6'] + $valid,
        'empty' => array_replace_recursive($valid, ['transport' => ['deprecation' => []]]),
        'deprecated false' => array_replace_recursive($valid, ['transport' => ['deprecation' => ['deprecated' => false]]]),
        'free text date' => array_replace_recursive($valid, ['transport' => ['deprecation' => ['sunsetAt' => 'next March']]]),
        'date only' => array_replace_recursive($valid, ['transport' => ['deprecation' => ['sunsetAt' => '2027-03-01']]]),
        'unsafe version' => array_replace_recursive($valid, ['transport' => ['deprecation' => ['apiVersion' => 'Bearer x']]]),
        'unknown key' => array_replace_recursive($valid, ['transport' => ['deprecation' => ['link' => 'https://provider.example']]]),
    ];
    $invalid['empty']['transport']['deprecation'] = [];
    foreach ($invalid as $name => $envelope) {
        expect(fn () => EnvelopeValidator::assertValid($envelope))
            ->toThrow(InvalidArgumentException::class, 'Invalid observation envelope', $name);
    }
});

it('reads a notice from where common clients keep response headers', function (): void {
    $transport = new DeprecationTransport;
    $collector = Collector::connect(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.charges',
            'sw_ing_'.str_repeat('s', 43),
        ),
        transport: $transport,
        buffer: new InMemoryBuffer(1000),
    );
    $operation = CallOperation::http(method: 'GET', routeTemplate: '/v1/charges/{chargeId}');
    $headers = ['Sunset' => [DEPRECATION_SUNSET], 'Authorization' => ['Bearer '.DEPRECATION_SECRET]];

    // A PSR-7 style response, a Laravel style response, and a provider SDK result.
    $collector->observeCall($operation, fn () => new class($headers)
    {
        /** @param array<string, list<string>> $headers */
        public function __construct(private array $headers) {}

        public function getStatusCode(): int
        {
            return 200;
        }

        /** @return array<string, list<string>> */
        public function getHeaders(): array
        {
            return $this->headers;
        }
    });
    $collector->observeCall($operation, fn () => new class($headers)
    {
        /** @param array<string, list<string>> $headers */
        public function __construct(private array $headers) {}

        public function status(): int
        {
            return 200;
        }

        /** @return array<string, list<string>> */
        public function headers(): array
        {
            return $this->headers;
        }
    });
    $collector->observeCall($operation, fn () => new class
    {
        public function getLastResponse(): object
        {
            return (object) ['code' => 200, 'headers' => new ArrayIterator(['sunset' => DEPRECATION_SUNSET])];
        }
    });
    // An explicit extractor, and one whose header bag throws.
    $collector->observeCall(
        CallOperation::http(
            method: 'GET',
            routeTemplate: '/v1/charges/{chargeId}',
            extract: fn (array $result): array => ['statusCode' => 200, 'headers' => $result['meta']],
        ),
        fn (): array => ['meta' => ['Deprecation' => 'true', 'X-API-Version' => 'v3']],
    );
    $collector->observeCall($operation, fn () => new class
    {
        public function getStatusCode(): int
        {
            return 200;
        }

        /** @return array<string, list<string>> */
        public function getHeaders(): array
        {
            throw new RuntimeException('header bag is broken');
        }
    });
    $collector->flush();

    $envelopes = $transport->envelopes();
    expect(array_column($envelopes, 'envelopeVersion'))->toBe(['0.7', '0.7', '0.7', '0.7', '0.4'])
        ->and($envelopes[0]['transport']['deprecation'])->toBe(['sunsetAt' => '2027-03-01T00:00:00.000Z'])
        ->and($envelopes[1]['transport']['deprecation'])->toBe(['sunsetAt' => '2027-03-01T00:00:00.000Z'])
        ->and($envelopes[2]['transport']['deprecation'])->toBe(['sunsetAt' => '2027-03-01T00:00:00.000Z'])
        ->and($envelopes[3]['transport']['deprecation'])->toBe(['deprecated' => true, 'apiVersion' => 'v3'])
        ->and($transport->body)->not->toContain('SENTINEL');
});
