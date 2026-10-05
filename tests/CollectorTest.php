<?php

declare(strict_types=1);

use Seamward\Collector\Buffer\InMemoryBuffer;
use Seamward\Collector\Collector;
use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Configuration\DeploymentContextResolver;
use Seamward\Collector\Configuration\RedactionPolicy;
use Seamward\Collector\Observation\Observation;
use Seamward\Collector\Observation\Operation;
use Seamward\Collector\Privacy\CorrelationHasher;
use Seamward\Collector\Privacy\Redactor;
use Seamward\Collector\Shipping\ShippingRequest;
use Seamward\Collector\Shipping\ShippingResponse;
use Seamward\Collector\Transport\Transport;

final class FakeTransport implements Transport
{
    /** @var list<ShippingRequest> */
    public array $requests = [];

    public ?Throwable $exception = null;

    public ShippingResponse $response;

    /** @var (Closure(ShippingRequest): ShippingResponse)|null */
    public ?Closure $responseFactory = null;

    public function __construct()
    {
        $this->response = new ShippingResponse(202);
    }

    public function send(ShippingRequest $request): ShippingResponse
    {
        $this->requests[] = $request;

        if ($this->exception) {
            throw $this->exception;
        }

        if ($this->responseFactory instanceof Closure) {
            return ($this->responseFactory)($request);
        }

        return $this->response;
    }
}

function collector(FakeTransport $transport, int $maxQueueSize = 1000): Collector
{
    return Collector::connect(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.candidate_results',
            'sw_ing_'.str_repeat('s', 43),
        ),
        transport: $transport,
        buffer: new InMemoryBuffer($maxQueueSize),
    );
}

function observation(string $route = '/v1/candidates'): Observation
{
    return new Observation(
        operation: Operation::outboundHttp('POST', $route),
        statusCode: 201,
        durationMs: 10,
        payload: (object) ['id' => 'candidate-1'],
    );
}

it('buffers observations until flush and signs the exact request body', function (): void {
    $transport = new FakeTransport;
    $collector = collector($transport);

    $collector->record(observation());
    expect($transport->requests)->toBeEmpty();

    $collector->flush();

    expect($transport->requests)->toHaveCount(1)
        ->and($transport->requests[0]->headers)->toHaveKeys([
            'Authorization',
            'Content-Type',
            'X-Seamward-Connection',
            'X-Seamward-Signature',
        ])
        ->and($collector->stats())->toMatchArray([
            'enqueued' => 1,
            'shipped' => 1,
            'rejected' => 0,
            'dropped' => 0,
            'failedBatches' => 0,
            'queueLength' => 0,
            'buildErrors' => 0,
        ]);
});

it('fails open and retains retryable batches', function (): void {
    $transport = new FakeTransport;
    $transport->exception = new RuntimeException('network unavailable');
    $collector = collector($transport);
    $collector->record(observation());

    expect(fn () => $collector->flush())->not->toThrow(Throwable::class)
        ->and($collector->stats()['failedBatches'])->toBe(1)
        ->and($collector->stats()['queueLength'])->toBe(1);
});

it('derives a hash key when an explicit policy leaves it empty', function (): void {
    $transport = new FakeTransport;
    $collector = Collector::connect(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.candidate_results',
            'sw_ing_'.str_repeat('s', 43),
        ),
        transport: $transport,
        policy: new RedactionPolicy(version: 'custom-v1'),
    );
    $collector->record(new Observation(
        operation: Operation::outboundHttp('POST', '/v1/candidates'),
        statusCode: 201,
        durationMs: 1,
        payload: null,
        correlation: ['sourceEventId' => 'prov_evt_9'],
    ));
    $collector->flush();

    $body = json_decode($transport->requests[0]->body, true, flags: JSON_THROW_ON_ERROR);
    $correlation = $body['envelopes'][0]['correlation'];
    expect($correlation['sourceEventIdHash'])->not->toBe(CorrelationHasher::hash('prov_evt_9', ''))
        ->and($correlation['hashNamespace'])->toStartWith('key:');
});

it('drops oldest observations when the bounded buffer overflows', function (): void {
    $transport = new FakeTransport;
    $collector = collector($transport, maxQueueSize: 2);

    $collector->record(observation('/first'));
    $collector->record(observation('/second'));
    $collector->record(observation('/third'));

    expect($collector->stats()['dropped'])->toBe(1)
        ->and($collector->stats()['queueLength'])->toBe(2);
});

it('handles mixed ingest responses without retrying rejected envelopes', function (): void {
    $transport = new FakeTransport;
    $transport->responseFactory = function (ShippingRequest $request): ShippingResponse {
        $body = json_decode($request->body, true, flags: JSON_THROW_ON_ERROR);

        return new ShippingResponse(207, json_encode([
            'accepted' => 1,
            'persisted' => 1,
            'results' => [
                ['index' => 0, 'accepted' => true, 'eventId' => $body['envelopes'][0]['eventId']],
                ['index' => 1, 'accepted' => false, 'issues' => ['invalid envelope']],
            ],
        ], JSON_THROW_ON_ERROR));
    };
    $collector = collector($transport);
    $collector->record(observation('/one'));
    $collector->record(observation('/two'));

    $collector->flush();

    expect($collector->stats()['shipped'])->toBe(1)
        ->and($collector->stats()['rejected'])->toBe(1)
        ->and($collector->stats()['queueLength'])->toBe(0);
});

it('removes permanently rejected batches from the retry queue', function (): void {
    $transport = new FakeTransport;
    $transport->response = new ShippingResponse(401, '{"error":"unauthenticated"}');
    $collector = collector($transport);
    $collector->record(observation());

    $collector->flush();

    expect($collector->stats()['rejected'])->toBe(1)
        ->and($collector->stats()['failedBatches'])->toBe(0)
        ->and($collector->stats()['queueLength'])->toBe(0);
});

it('retains a malformed mixed response for a safe retry', function (): void {
    $transport = new FakeTransport;
    $transport->response = new ShippingResponse(207, '{"results":[]}');
    $collector = collector($transport);
    $collector->record(observation());

    $collector->flush();

    expect($collector->stats()['failedBatches'])->toBe(1)
        ->and($collector->stats()['queueLength'])->toBe(1);
});

it('retains a misaligned mixed response for a safe retry', function (): void {
    $transport = new FakeTransport;
    $transport->response = new ShippingResponse(207, json_encode([
        'accepted' => 1,
        'persisted' => 1,
        'results' => [
            ['index' => 1, 'accepted' => true, 'eventId' => 'evt_one'],
            ['index' => 0, 'accepted' => false, 'issues' => ['invalid envelope']],
        ],
    ], JSON_THROW_ON_ERROR));
    $collector = collector($transport);
    $collector->record(observation('/one'));
    $collector->record(observation('/two'));

    $collector->flush();

    expect($collector->stats()['failedBatches'])->toBe(1)
        ->and($collector->stats()['queueLength'])->toBe(2);
});

it('retains a mixed response that echoes the wrong accepted event', function (): void {
    $transport = new FakeTransport;
    $transport->response = new ShippingResponse(207, json_encode([
        'accepted' => 1,
        'persisted' => 1,
        'results' => [
            ['index' => 0, 'accepted' => true, 'eventId' => 'evt_wrong'],
        ],
    ], JSON_THROW_ON_ERROR));
    $collector = collector($transport);
    $collector->record(observation());

    $collector->flush();

    expect($collector->stats()['failedBatches'])->toBe(1)
        ->and($collector->stats()['queueLength'])->toBe(1);
});

it('never lets collector build failures escape into the application', function (): void {
    $transport = new FakeTransport;
    $collector = collector($transport);

    expect(fn () => $collector->record(observation('https://unsafe.example/path')))
        ->not->toThrow(Throwable::class)
        ->and($collector->stats()['buildErrors'])->toBe(1);
});

it('rejects invalid protocol status codes without affecting the application', function (): void {
    $transport = new FakeTransport;
    $collector = collector($transport);

    $collector->record(new Observation(
        operation: Operation::outboundHttp('POST', '/v1/candidates'),
        statusCode: 42,
        durationMs: 10,
        payload: null,
    ));

    expect($collector->stats()['buildErrors'])->toBe(1)
        ->and($collector->stats()['queueLength'])->toBe(0);
});

it('drops poisoned payloads before they can block later delivery', function (mixed $payload): void {
    $transport = new FakeTransport;
    $collector = collector($transport);
    $payload = $payload instanceof Closure ? $payload() : $payload;

    $collector->record(new Observation(
        operation: Operation::outboundHttp('POST', '/v1/poisoned'),
        statusCode: 200,
        durationMs: 1,
        payload: $payload,
    ));
    $collector->record(observation('/valid'));
    $collector->flush();

    expect($collector->stats()['buildErrors'])->toBe(1)
        ->and($collector->stats()['shipped'])->toBe(1)
        ->and($collector->stats()['queueLength'])->toBe(0);
})->with([
    'NAN' => NAN,
    'positive infinity' => INF,
    'negative infinity' => -INF,
    'invalid UTF-8' => "\xB1\x31",
    'invalid UTF-8 object key' => fn (): array => ["\xB1\x31" => 'value'],
]);

it('offers the same recursive payload and header redaction helpers as Node', function (): void {
    $policy = new RedactionPolicy(
        version: 'privacy-v2',
        hashKey: 'tenant-key',
        dropFields: ['password'],
        hashFields: ['email'],
    );

    expect(Redactor::payload((object) [
        'email' => 'person@example.com',
        'nested' => (object) ['password' => 'secret', 'name' => 'Anthony'],
    ], $policy))->toEqual((object) [
        'email' => CorrelationHasher::hash('person@example.com', 'tenant-key'),
        'nested' => (object) ['name' => 'Anthony'],
    ])->and(Redactor::headers([
        'Authorization' => 'Bearer secret',
        'X-Api-Key' => 'secret',
        'X-Request-Id' => 'request-1',
    ], $policy))->toBe(['X-Request-Id' => 'request-1']);
});

it('provides first-class queue and scheduled-feed operation identities', function (): void {
    expect(Operation::queuePublish('candidate-events'))->toMatchArray([
        'direction' => 'outbound',
        'protocol' => 'queue',
        'method' => 'POST',
        'routeTemplate' => 'candidate-events',
        'payloadLocation' => 'message',
    ])->and(Operation::queueConsume('candidate-events'))->toMatchArray([
        'direction' => 'inbound',
        'protocol' => 'queue',
    ])->and(Operation::scheduledFeed('candidate-import', 'inbound'))->toMatchArray([
        'direction' => 'inbound',
        'protocol' => 'scheduled-feed',
        'routeTemplate' => 'candidate-import',
    ]);
});

it('wraps queue and scheduled-feed handlers while preserving return values', function (): void {
    $transport = new FakeTransport;
    $collector = collector($transport);

    $published = $collector->observeQueuePublish(
        queueName: 'candidate-events',
        message: (object) ['id' => 'cand_1'],
        publisher: fn (stdClass $message): string => 'published:'.$message->id,
    );
    $consumed = $collector->observeQueueConsumer(
        queueName: 'candidate-events',
        message: (object) ['id' => 'cand_2'],
        consumer: fn (stdClass $message): array => ['disposition' => 'rejected', 'id' => $message->id],
    );
    $feed = $collector->observeScheduledFeed(
        feedName: 'candidate-import',
        direction: 'inbound',
        payload: [(object) ['id' => 'cand_3']],
        handler: fn (array $payload): string => 'rows:'.count($payload),
    );
    $collector->flush();

    $body = json_decode($transport->requests[0]->body, true, flags: JSON_THROW_ON_ERROR);
    $envelopes = $body['envelopes'];

    expect($published)->toBe('published:cand_1')
        ->and($consumed)->toBe(['disposition' => 'rejected', 'id' => 'cand_2'])
        ->and($feed)->toBe('rows:1')
        ->and($collector->stats()['shipped'])->toBe(3)
        ->and(array_map(fn (array $envelope): array => [
            $envelope['direction'],
            $envelope['protocol'],
            $envelope['transport']['routeTemplate'],
            $envelope['transport']['payloadLocation'],
            $envelope['transport']['statusCode'],
        ], $envelopes))->toBe([
            ['outbound', 'queue', 'candidate-events', 'message', 202],
            ['inbound', 'queue', 'candidate-events', 'message', 422],
            ['inbound', 'scheduled-feed', 'candidate-import', 'message', 200],
        ])
        ->and($transport->requests[0]->body)->not->toContain('cand_1')
        ->and($transport->requests[0]->body)->not->toContain('cand_2')
        ->and($transport->requests[0]->body)->not->toContain('cand_3');
});

it('records wrapper failures and rethrows the original host exception', function (): void {
    $transport = new FakeTransport;
    $collector = collector($transport);
    $exception = new RuntimeException('queue unavailable');

    expect(fn () => $collector->observeQueuePublish(
        queueName: 'candidate-events',
        message: null,
        publisher: fn () => throw $exception,
    ))->toThrow($exception);

    $collector->flush();
    $body = json_decode($transport->requests[0]->body, true, flags: JSON_THROW_ON_ERROR);
    expect($collector->stats()['shipped'])->toBe(1)
        ->and($body['envelopes'][0]['transport']['statusCode'])->toBe(500)
        ->and($body['envelopes'][0]['outcome'])->toBe(['accepted' => false]);
});

it('applies queue result metadata overrides without exposing raw identifiers', function (): void {
    $transport = new FakeTransport;
    $collector = collector($transport);

    $result = $collector->observeQueuePublish(
        queueName: 'candidate-events',
        message: null,
        publisher: fn (): array => [
            'eventType' => 'candidate.deferred',
            'correlation' => ['sourceEventId' => 'provider-event-9'],
            'outcome' => [
                'accepted' => false,
                'businessObjectType' => 'candidate',
                'businessObjectId' => 'candidate-9',
            ],
        ],
        eventType: 'candidate.published',
    );
    $collector->flush();
    $body = json_decode($transport->requests[0]->body, true, flags: JSON_THROW_ON_ERROR);
    $envelope = $body['envelopes'][0];

    expect($result['eventType'])->toBe('candidate.deferred')
        ->and($envelope['eventType'])->toBe('candidate.deferred')
        ->and($envelope['transport']['statusCode'])->toBe(202)
        ->and($envelope['outcome']['accepted'])->toBeFalse()
        ->and($envelope['correlation']['sourceEventIdHash'])->toStartWith('sha256:')
        ->and($envelope['outcome']['businessObjectIdHash'])->toStartWith('sha256:')
        ->and($transport->requests[0]->body)->not->toContain('provider-event-9')
        ->and($transport->requests[0]->body)->not->toContain('candidate-9');
});

it('ignores unreadable callback metadata without changing the successful host result', function (): void {
    $transport = new FakeTransport;
    $collector = collector($transport);
    $result = new class
    {
        public string $disposition;
    };

    $returned = $collector->observeQueuePublish(
        queueName: 'candidate-events',
        message: null,
        publisher: fn (): object => $result,
    );
    $collector->flush();

    expect($returned)->toBe($result)
        ->and($collector->stats()['shipped'])->toBe(1)
        ->and($collector->stats()['buildErrors'])->toBe(0);
});

it('resolves bounded deployment context with explicit values taking precedence', function (): void {
    expect(DeploymentContextResolver::resolve(
        explicit: ['service' => 'candidate-api'],
        environment: [
            'SEAMWARD_SERVICE' => 'ignored-service',
            'VERCEL_GIT_COMMIT_SHA' => 'A84C90F123456789',
        ],
    ))->toBe([
        'service' => 'candidate-api',
        'release' => 'a84c90f12345',
        'commitSha' => 'a84c90f123456789',
    ]);
});

it('stamps resolved deployment context onto collector observations', function (): void {
    $transport = new FakeTransport;
    $collector = Collector::connect(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.candidate_results',
            'sw_ing_'.str_repeat('s', 43),
        ),
        transport: $transport,
        deployment: ['service' => 'candidate-api', 'release' => 'v2.4.1'],
    );

    $collector->record(observation());
    $collector->flush();
    $body = json_decode($transport->requests[0]->body, true, flags: JSON_THROW_ON_ERROR);

    expect($body['envelopes'][0]['deployment'])->toBe([
        'service' => 'candidate-api',
        'release' => 'v2.4.1',
    ]);
});

it('lets a valid per-observation deployment override the collector default', function (): void {
    $transport = new FakeTransport;
    $collector = Collector::connect(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.candidate_results',
            'sw_ing_'.str_repeat('s', 43),
        ),
        transport: $transport,
        deployment: ['service' => 'default-service'],
    );
    $collector->record(new Observation(
        operation: Operation::outboundHttp('GET', '/v1/candidates'),
        statusCode: 200,
        durationMs: 1,
        payload: null,
        deployment: ['service' => 'observation-service'],
    ));
    $collector->flush();
    $body = json_decode($transport->requests[0]->body, true, flags: JSON_THROW_ON_ERROR);

    expect($body['envelopes'][0]['deployment'])->toBe(['service' => 'observation-service']);
});

it('keeps invalid queue metadata out of the host callback path', function (): void {
    $transport = new FakeTransport;
    $collector = collector($transport);

    $result = $collector->observeQueuePublish(
        queueName: 'message id with spaces',
        message: null,
        publisher: fn (): string => 'host-result',
    );

    expect($result)->toBe('host-result')
        ->and($collector->stats()['buildErrors'])->toBe(1)
        ->and($collector->stats()['queueLength'])->toBe(0);
});

it('sends a provider sequence position and a feed expected interval', function (): void {
    $transport = new FakeTransport;
    $collector = collector($transport);

    $collector->observeScheduledFeed(
        feedName: 'hourly-candidate-import',
        direction: 'inbound',
        payload: [(object) ['id' => 'cand_9']],
        handler: fn (array $payload): int => count($payload),
        correlation: ['sequence' => 7],
        expectedIntervalMs: 3_600_000,
    );
    $collector->record(new Observation(
        operation: Operation::inboundWebhook('/webhooks/candidates'),
        statusCode: 202,
        durationMs: 4,
        payload: (object) ['id' => 'cand_10'],
        correlation: ['sequence' => 0, 'traceId' => 'tr_1'],
    ));
    $collector->flush();
    $envelopes = json_decode($transport->requests[0]->body, true, flags: JSON_THROW_ON_ERROR)['envelopes'];

    expect($envelopes)->toHaveCount(2)
        ->and($envelopes[0]['correlation']['sequence'])->toBe(7)
        ->and($envelopes[0]['transport']['expectedIntervalMs'])->toBe(3_600_000)
        ->and($envelopes[1]['correlation']['sequence'])->toBe(0)
        ->and($envelopes[1]['correlation']['traceId'])->toBe('tr_1')
        ->and($envelopes[1]['transport'])->not->toHaveKey('expectedIntervalMs');
});

it('drops unusable sequence and interval values instead of losing the observation', function (mixed $sequence, mixed $interval, string $protocol): void {
    $transport = new FakeTransport;
    $collector = collector($transport);

    $collector->record(new Observation(
        operation: $protocol === 'scheduled-feed'
            ? Operation::scheduledFeed('hourly-candidate-import', 'inbound')
            : Operation::inboundWebhook('/webhooks/candidates'),
        statusCode: 200,
        durationMs: 4,
        payload: null,
        correlation: ['sequence' => $sequence],
        expectedIntervalMs: $interval,
    ));
    $collector->flush();
    $envelopes = json_decode($transport->requests[0]->body, true, flags: JSON_THROW_ON_ERROR)['envelopes'];

    expect($collector->stats()['buildErrors'])->toBe(0)
        ->and($envelopes)->toHaveCount(1)
        ->and($envelopes[0]['correlation'])->not->toHaveKey('sequence')
        ->and($envelopes[0]['transport'])->not->toHaveKey('expectedIntervalMs');
})->with([
    'negative sequence, zero interval' => [-1, 0, 'scheduled-feed'],
    'string sequence, oversized interval' => ['7', 31_622_400_001, 'scheduled-feed'],
    'fractional sequence, interval on a webhook' => [1.5, 3_600_000, 'http-webhook'],
]);
