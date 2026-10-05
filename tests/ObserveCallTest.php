<?php

declare(strict_types=1);

use Seamward\Collector\Buffer\InMemoryBuffer;
use Seamward\Collector\Collector;
use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Envelope\EnvelopeValidator;
use Seamward\Collector\Observation\CallOperation;
use Seamward\Collector\Observation\Observation;
use Seamward\Collector\Observation\Operation;
use Seamward\Collector\Observation\OperationTarget;
use Seamward\Collector\Shipping\ShippingRequest;
use Seamward\Collector\Shipping\ShippingResponse;
use Seamward\Collector\Transport\Transport;

const OBSERVE_CALL_SECRET = 'sk_live_SENTINEL_do_not_ship';

final class RecordingTransport implements Transport
{
    /** @var list<ShippingRequest> */
    public array $requests = [];

    public function send(ShippingRequest $request): ShippingResponse
    {
        $this->requests[] = $request;

        return new ShippingResponse(202);
    }

    /** @return list<array<string, mixed>> */
    public function envelopes(): array
    {
        $envelopes = [];
        foreach ($this->requests as $request) {
            $body = json_decode($request->body, true, flags: JSON_THROW_ON_ERROR);
            array_push($envelopes, ...$body['envelopes']);
        }

        return $envelopes;
    }

    public function body(): string
    {
        return implode('', array_map(fn (ShippingRequest $request): string => $request->body, $this->requests));
    }
}

function callCollector(RecordingTransport $transport): Collector
{
    return Collector::connect(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.payment_intents',
            'sw_ing_'.str_repeat('s', 43),
        ),
        transport: $transport,
        buffer: new InMemoryBuffer(1000),
    );
}

/** Customer code: defined once, reused at every call site. */
function retrievePaymentIntent(?Closure $extract = null, ?Closure $extractError = null): CallOperation
{
    return CallOperation::http(
        method: 'GET',
        routeTemplate: '/v1/payment_intents/{paymentIntentId}',
        businessObjectType: 'payment_intent',
        extract: $extract,
        extractError: $extractError,
    );
}

/** @return array<string, mixed> */
function observedCall(Collector $collector, RecordingTransport $transport): array
{
    $collector->flush();
    $envelopes = $transport->envelopes();
    expect($envelopes)->toHaveCount(1);

    return $envelopes[0];
}

it('returns the original result and records one readable observation', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);
    $sdkResult = (object) ['status' => 200, 'id' => 'pi_123'];

    $returned = $collector->observeCall(retrievePaymentIntent(), fn () => $sdkResult);
    $envelope = observedCall($collector, $transport);

    expect($returned)->toBe($sdkResult)
        ->and($envelope['envelopeVersion'])->toBe('0.4')
        ->and($envelope['direction'])->toBe('outbound')
        ->and($envelope['protocol'])->toBe('http-api')
        ->and($envelope['transport']['method'])->toBe('GET')
        ->and($envelope['transport']['routeTemplate'])->toBe('/v1/payment_intents/{}')
        ->and($envelope['transport']['displayRouteTemplate'])->toBe('/v1/payment_intents/:paymentIntentId')
        ->and($envelope['transport']['payloadLocation'])->toBe('response')
        ->and($envelope['transport']['statusCode'])->toBe(200)
        ->and($envelope['transport'])->not->toHaveKey('statusState')
        ->and($envelope['outcome'])->toBe(['accepted' => true, 'businessObjectType' => 'payment_intent']);
});

it('reuses one operation definition across invocations with different references', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);
    $operation = retrievePaymentIntent();

    $collector->observeCall($operation, fn () => ['status' => 200], reference: 'pi_first_customer_value');
    $collector->observeCall($operation, fn () => ['status' => 200], reference: 'pi_second_customer_value');
    $collector->flush();
    $envelopes = $transport->envelopes();

    expect($envelopes)->toHaveCount(2)
        ->and($envelopes[0]['transport']['routeTemplate'])->toBe($envelopes[1]['transport']['routeTemplate'])
        ->and($envelopes[0]['outcome']['businessObjectIdHash'])->toMatch('/^sha256:[0-9a-f]{64}$/')
        ->and($envelopes[1]['outcome']['businessObjectIdHash'])->not->toBe($envelopes[0]['outcome']['businessObjectIdHash'])
        ->and($transport->body())->not->toContain('customer_value');
});

it('records an unknown status instead of dropping the observation', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);
    $opaque = (object) ['id' => 'pi_123', 'object' => 'payment_intent'];

    $returned = $collector->observeCall(retrievePaymentIntent(), fn () => $opaque);
    $envelope = observedCall($collector, $transport);

    expect($returned)->toBe($opaque)
        ->and($envelope['transport']['statusCode'])->toBe(0)
        ->and($envelope['transport']['statusState'])->toBe('unknown')
        ->and($envelope['payload']['schemaInspected'])->toBeFalse()
        ->and($envelope['outcome']['accepted'])->toBeTrue()
        ->and($collector->stats()['extractionErrors'])->toBe(0);
});

it('reads the status from common result shapes by default', function (mixed $result, int $status): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);

    $collector->observeCall(retrievePaymentIntent(), fn () => $result);
    $envelope = observedCall($collector, $transport);

    expect($envelope['transport']['statusCode'])->toBe($status)
        ->and($envelope['transport'])->not->toHaveKey('statusState');
})->with([
    'array status' => [['status' => 201], 201],
    'array statusCode' => [['statusCode' => 204], 204],
    'object property' => [(object) ['statusCode' => 202], 202],
    'getStatusCode method' => [new class
    {
        public function getStatusCode(): int
        {
            return 200;
        }
    }, 200],
    'status method' => [new class
    {
        public function status(): int
        {
            return 206;
        }
    }, 206],
    'nested response' => [['response' => ['status' => 203]], 203],
    'getLastResponse()->code' => [new class
    {
        public function getLastResponse(): object
        {
            return (object) ['code' => 200];
        }
    }, 200],
    '@metadata statusCode' => [['@metadata' => ['statusCode' => 200]], 200],
]);

it('treats an implausible extracted status as unknown', function (mixed $statusCode): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);

    $collector->observeCall(
        retrievePaymentIntent(extract: fn (): array => ['statusCode' => $statusCode]),
        fn () => [],
    );
    $envelope = observedCall($collector, $transport);

    expect($envelope['transport']['statusCode'])->toBe(0)
        ->and($envelope['transport']['statusState'])->toBe('unknown');
})->with([999, 42, '200', 200.5, null]);

it('uses an explicit extractor for status and payload shape', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);

    $collector->observeCall(
        retrievePaymentIntent(extract: fn (array $result): array => [
            'statusCode' => $result['http'],
            'payload' => $result['body'],
        ]),
        fn () => ['http' => 200, 'body' => (object) ['amount' => 1050]],
    );
    $envelope = observedCall($collector, $transport);

    expect($envelope['transport']['statusCode'])->toBe(200)
        ->and($envelope['payload']['schemaShape'])->toBe([
            'kind' => 'object',
            'fields' => ['amount' => ['kind' => 'number']],
        ])
        ->and($envelope['payload'])->not->toHaveKey('schemaInspected')
        ->and($transport->body())->not->toContain('1050');
});

it('distinguishes an inspected null payload from an uninspected one', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);

    $collector->observeCall(
        retrievePaymentIntent(extract: fn (): array => ['statusCode' => 204, 'payload' => null]),
        fn () => null,
    );
    $envelope = observedCall($collector, $transport);

    expect($envelope['payload']['schemaShape'])->toBe(['kind' => 'null'])
        ->and($envelope['payload'])->not->toHaveKey('schemaInspected');
});

it('fails open when the success extractor throws', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);
    $sdkResult = (object) ['id' => 'pi_123'];

    $returned = $collector->observeCall(
        retrievePaymentIntent(extract: fn () => throw new LogicException('extractor bug')),
        fn () => $sdkResult,
    );
    $envelope = observedCall($collector, $transport);

    expect($returned)->toBe($sdkResult)
        ->and($envelope['transport']['statusState'])->toBe('unknown')
        ->and($envelope['outcome']['accepted'])->toBeTrue()
        ->and($collector->stats()['extractionErrors'])->toBe(1);
});

it('rethrows the same provider exception and records its HTTP status', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);
    $providerException = new class('card_declined') extends RuntimeException
    {
        public function getHttpStatus(): int
        {
            return 402;
        }
    };

    expect(fn () => $collector->observeCall(retrievePaymentIntent(), fn () => throw $providerException))
        ->toThrow($providerException);
    $envelope = observedCall($collector, $transport);

    expect($envelope['transport']['statusCode'])->toBe(402)
        ->and($envelope['outcome']['accepted'])->toBeFalse();
});

it('reads the status from an exception response by default', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);
    $exception = new class('server error') extends RuntimeException
    {
        public function getResponse(): object
        {
            return new class
            {
                public function getStatusCode(): int
                {
                    return 503;
                }
            };
        }
    };

    expect(fn () => $collector->observeCall(retrievePaymentIntent(), fn () => throw $exception))
        ->toThrow($exception);

    expect(observedCall($collector, $transport)['transport']['statusCode'])->toBe(503);
});

it('records no response only when the extractor establishes it', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);
    $exception = new RuntimeException('connection refused');

    expect(fn () => $collector->observeCall(
        retrievePaymentIntent(extractError: fn (): array => ['noResponse' => true]),
        fn () => throw $exception,
    ))->toThrow($exception);
    $envelope = observedCall($collector, $transport);

    expect($envelope['transport']['statusCode'])->toBe(0)
        ->and($envelope['transport']['statusState'])->toBe('no-response')
        ->and($envelope['outcome']['accepted'])->toBeFalse();
});

it('records an unknown status for an exception it cannot interpret', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);
    $exception = new RuntimeException('something else', 404);

    expect(fn () => $collector->observeCall(retrievePaymentIntent(), fn () => throw $exception))
        ->toThrow($exception);
    $envelope = observedCall($collector, $transport);

    expect($envelope['transport']['statusCode'])->toBe(0)
        ->and($envelope['transport']['statusState'])->toBe('unknown')
        ->and($envelope['outcome']['accepted'])->toBeFalse();
});

it('never lets an error extractor replace the host exception', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);
    $exception = new RuntimeException('provider failed');

    expect(fn () => $collector->observeCall(
        retrievePaymentIntent(extractError: fn () => throw new LogicException('extractor bug')),
        fn () => throw $exception,
    ))->toThrow($exception);
    $envelope = observedCall($collector, $transport);

    expect($envelope['transport']['statusState'])->toBe('unknown')
        ->and($collector->stats()['extractionErrors'])->toBe(1);
});

it('falls back to the built-in reading when an extractor returns null', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);
    $exception = new class('declined') extends RuntimeException
    {
        public function getHttpStatus(): int
        {
            return 402;
        }
    };

    $collector->observeCall(retrievePaymentIntent(extract: fn () => null), fn () => ['status' => 201]);
    expect(fn () => $collector->observeCall(
        retrievePaymentIntent(extractError: fn () => null),
        fn () => throw $exception,
    ))->toThrow($exception);
    $collector->flush();
    $envelopes = $transport->envelopes();

    expect($envelopes[0]['transport']['statusCode'])->toBe(201)
        ->and($envelopes[1]['transport']['statusCode'])->toBe(402)
        ->and($collector->stats()['extractionErrors'])->toBe(0);
});

it('never ships SDK objects, headers, or exception text', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);

    $collector->observeCall(retrievePaymentIntent(), fn () => (object) [
        'status' => 200,
        'headers' => ['Authorization' => 'Bearer '.OBSERVE_CALL_SECRET],
        'config' => ['apiKey' => OBSERVE_CALL_SECRET],
        'data' => ['client_secret' => OBSERVE_CALL_SECRET],
    ]);
    try {
        $collector->observeCall(
            retrievePaymentIntent(),
            fn () => throw new RuntimeException('failed with '.OBSERVE_CALL_SECRET),
        );
    } catch (RuntimeException) {
    }
    $collector->flush();

    expect($transport->envelopes())->toHaveCount(2)
        ->and($transport->body())->not->toContain('SENTINEL');
});

it('observes request-side evidence when the operation says so', function (): void {
    $transport = new RecordingTransport;
    $collector = callCollector($transport);

    $collector->observeCall(
        CallOperation::http('POST', '/v1/payment_intents', payloadLocation: 'request'),
        fn () => ['status' => 200],
        requestPayload: (object) ['amount' => 1050, 'currency' => 'gbp'],
    );
    $envelope = observedCall($collector, $transport);

    expect($envelope['transport']['payloadLocation'])->toBe('request')
        ->and($envelope['transport'])->not->toHaveKey('displayRouteTemplate')
        ->and($envelope['payload']['schemaShape'])->toBe([
            'kind' => 'object',
            'fields' => ['amount' => ['kind' => 'number'], 'currency' => ['kind' => 'string']],
        ]);
});

it('keeps new observation fields when the collector stamps deployment context', function (): void {
    $transport = new RecordingTransport;
    $collector = Collector::connect(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.payment_intents',
            'sw_ing_'.str_repeat('s', 43),
        ),
        transport: $transport,
        deployment: ['service' => 'payments-api'],
        deploymentEnvironment: [],
    );

    $collector->record(new Observation(
        operation: Operation::outboundHttp('GET', '/v1/payment_intents/:paymentIntentId'),
        statusCode: 0,
        durationMs: 3,
        payload: null,
        outcome: ['accepted' => true],
        statusState: 'unknown',
        payloadInspected: false,
    ));
    $envelope = observedCall($collector, $transport);

    expect($envelope['deployment'])->toBe(['service' => 'payments-api'])
        ->and($envelope['transport']['statusState'])->toBe('unknown')
        ->and($envelope['payload']['schemaInspected'])->toBeFalse();
});

it('renders display templates with Node wire semantics', function (string $input, ?string $expected): void {
    expect(OperationTarget::display($input, 'http-api'))->toBe($expected);
})->with([
    ['/v1/payment_intents/:paymentIntentId', '/v1/payment_intents/:paymentIntentId'],
    ['/v1/payment_intents/{paymentIntentId}', '/v1/payment_intents/:paymentIntentId'],
    ['/jobs/{job}/applications/{application}', '/jobs/:job/applications/:application'],
    ['/webhooks/candidates', null],
    ['/v1/payment_intents/{}', null],
    ['/v1/payment_intents/:9id', null],
    ['/v1/payment_intents/{id:[0-9]+}', null],
    ['/v1/x/:'.str_repeat('a', 65), null],
]);

it('renders no display template for queue and feed labels', function (): void {
    expect(OperationTarget::display('payments.created', 'queue'))->toBeNull()
        ->and(OperationTarget::display('nightly-import', 'scheduled-feed'))->toBeNull();
});

it('agrees with the shared v0.4 envelope corpus', function (array $case): void {
    $validate = fn () => EnvelopeValidator::assertValid($case['envelope']);
    // PHP emits and validates v0.2 and v0.4. The corpus's v0.3 cases are all
    // rejections, which an unsupported version satisfies as well.
    if ($case['valid']) {
        $validate();
        expect(true)->toBeTrue();
    } else {
        expect($validate)->toThrow(InvalidArgumentException::class);
    }
})->with(function (): array {
    $path = __DIR__.'/fixtures/collector-conformance-v0.4.json';
    $cases = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['cases'];

    return array_combine(
        array_column($cases, 'name'),
        array_map(fn (array $case): array => [$case], $cases),
    );
});
