<?php

declare(strict_types=1);

use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Configuration\RedactionPolicy;
use Seamward\Collector\Envelope\EnvelopeBuilder;
use Seamward\Collector\Envelope\EnvelopeValidator;
use Seamward\Collector\Observation\Observation;
use Seamward\Collector\Observation\Operation;
use Seamward\Collector\Privacy\CorrelationHasher;
use Seamward\Collector\Privacy\JsonValue;
use Seamward\Collector\Privacy\ShapeBuilder;
use Seamward\Collector\Shipping\BatchSigner;

/** @return array<string, mixed> */
function conformanceFixture(): array
{
    $path = __DIR__.'/fixtures/collector-conformance-v0.2.json';

    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

it('matches the shared Node shape and fingerprint fixtures', function (): void {
    foreach (conformanceFixture()['shapeCases'] as $case) {
        $value = JsonValue::decode($case['json']);

        $shape = ShapeBuilder::shape($value);
        expect(ShapeBuilder::signature($value))->toBe($case['signature'])
            ->and(ShapeBuilder::fingerprint($value))->toBe($case['fingerprint'])
            ->and(json_decode(json_encode($shape, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR))
            ->toBe($case['shape']);
    }
});

it('preserves empty JSON objects separately from empty arrays', function (): void {
    expect(ShapeBuilder::signature(JsonValue::decode('{}')))->toBe('{}')
        ->and(ShapeBuilder::signature(JsonValue::decode('[]')))->toBe('[]')
        ->and(json_encode(ShapeBuilder::shape(JsonValue::decode('{}')), JSON_THROW_ON_ERROR))
        ->toBe('{"kind":"object","fields":{}}');
});

it('treats associative PHP arrays as JSON objects', function (): void {
    expect(ShapeBuilder::signature(['id' => 'candidate-1']))->toBe('{id:string}')
        ->and(ShapeBuilder::shape(['id' => 'candidate-1']))->toBe([
            'kind' => 'object',
            'fields' => ['id' => ['kind' => 'string']],
        ]);
});

it('never exposes non-public object properties in payload shapes', function (): void {
    $payload = new class extends stdClass
    {
        private string $secret = 'private-value';

        protected string $token = 'protected-value';

        public string $safe = 'public-value';

        public function nonPublicLength(): int
        {
            return strlen($this->secret.$this->token);
        }
    };

    expect($payload->nonPublicLength())->toBeGreaterThan(0)
        ->and(ShapeBuilder::signature($payload))->toBe('{safe:string}')
        ->and(json_encode(ShapeBuilder::shape($payload), JSON_THROW_ON_ERROR))
        ->toBe('{"kind":"object","fields":{"safe":{"kind":"string"}}}');
});

it('matches shared hashing and signing fixtures', function (): void {
    $fixture = conformanceFixture();
    $hashes = $fixture['hashCases'];

    foreach ($hashes['values'] as $value => $expected) {
        expect(CorrelationHasher::hash($value, $hashes['key']))->toBe($expected);
    }

    expect(CorrelationHasher::namespace($hashes['key']))->toBe($hashes['namespace']);

    $signing = $fixture['signingCase'];
    expect(BatchSigner::sign($signing['body'], $signing['secret'], $signing['timestamp']))
        ->toBe($signing['signature']);
});

it('matches the shared default hash-key derivation', function (): void {
    $case = conformanceFixture()['defaultHashDerivation'];

    expect(CorrelationHasher::defaultKey($case['ingestToken']))->toBe($case['hashKey'])
        ->and(CorrelationHasher::namespace($case['hashKey']))->toBe($case['hashNamespace']);
});

it('builds the same observation envelope as the Node collector', function (): void {
    $case = conformanceFixture()['envelopeCase'];
    $input = $case['input'];
    $policy = new RedactionPolicy(
        version: $case['policy']['version'],
        hashKey: $case['policy']['hashKey'],
        hashNamespace: $case['policy']['hashNamespace'],
    );
    $builder = new EnvelopeBuilder(
        now: fn (): DateTimeImmutable => new DateTimeImmutable($case['clock']),
        newId: fn (): string => $case['eventIdToken'],
    );

    $envelope = $builder->build(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.candidate_results',
            'sw_ing_'.str_repeat('s', 43),
        ),
        observation: Observation::fromArray([
            ...$input,
            'payload' => JsonValue::decode($input['payloadJson']),
        ]),
        policy: $policy,
    );

    // The shared fixture records a v0.2 envelope. PHP now emits v0.4 with the same body.
    expect($envelope)->toBe([...$case['expected'], 'envelopeVersion' => '0.4']);
});

it('rejects every invalid envelope in the shared cross-runtime fixture', function (array $case): void {
    $envelope = conformanceFixture()['envelopeCase']['expected'];
    $target = &$envelope;
    $last = array_pop($case['path']);
    foreach ($case['path'] as $segment) {
        $target = &$target[$segment];
    }
    if ($case['remove'] ?? false) {
        unset($target[$last]);
    } elseif (isset($case['repeatValue'])) {
        $target[$last] = ($case['valuePrefix'] ?? '').str_repeat($case['value'], (int) $case['repeatValue']);
    } else {
        $target[$last] = $case['value'];
    }

    expect(fn () => EnvelopeValidator::assertValid($envelope))
        ->toThrow(InvalidArgumentException::class);
})->with(fn (): array => array_combine(
    array_column(conformanceFixture()['invalidEnvelopeCases'], 'name'),
    array_map(fn (array $case): array => [$case], conformanceFixture()['invalidEnvelopeCases']),
));

it('projects shared queue and feed cases with Node wire semantics', function (array $case): void {
    $fixture = conformanceFixture();
    $input = $case['input'];
    $builder = new EnvelopeBuilder(
        now: fn (): DateTimeImmutable => new DateTimeImmutable($fixture['envelopeCase']['clock']),
        newId: fn (): string => $case['eventIdToken'],
    );
    $envelope = $builder->build(
        Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.candidate_results',
            'sw_ing_'.str_repeat('s', 43),
        ),
        Observation::fromArray([
            ...$input,
            'payload' => JsonValue::decode($input['payloadJson']),
        ]),
        new RedactionPolicy(
            version: $fixture['envelopeCase']['policy']['version'],
            hashKey: $fixture['envelopeCase']['policy']['hashKey'],
        ),
    );

    expect($envelope)->toMatchArray([
        'eventId' => 'evt_'.$case['eventIdToken'],
        'direction' => $input['direction'],
        'protocol' => $input['protocol'],
        'eventType' => $input['eventType'],
        'transport' => [
            'method' => 'POST',
            'routeTemplate' => $input['routeTemplate'],
            'payloadLocation' => 'message',
            'statusCode' => $input['statusCode'],
            'durationMs' => $input['durationMs'],
            'attempt' => $input['attempt'],
        ],
        'outcome' => $input['outcome'],
    ]);
})->with(fn (): array => array_combine(
    array_column(conformanceFixture()['operationCases'], 'name'),
    array_map(fn (array $case): array => [$case], conformanceFixture()['operationCases']),
));

it('normalizes shared operation targets with Node wire semantics', function (array $case): void {
    $fixture = conformanceFixture();
    $input = $case['input'];
    $repeat = (int) ($case['routeTemplateRepeat'] ?? 1);
    $input['routeTemplate'] = str_repeat($input['routeTemplate'], $repeat);
    $builder = new EnvelopeBuilder(
        now: fn (): DateTimeImmutable => new DateTimeImmutable($fixture['envelopeCase']['clock']),
        newId: fn (): string => $case['eventIdToken'],
    );
    $envelope = $builder->build(
        Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.candidate_results',
            'sw_ing_'.str_repeat('s', 43),
        ),
        Observation::fromArray([
            ...$input,
            'payload' => JsonValue::decode($input['payloadJson']),
        ]),
        new RedactionPolicy(
            version: $fixture['envelopeCase']['policy']['version'],
            hashKey: $fixture['envelopeCase']['policy']['hashKey'],
        ),
    );

    expect($envelope['transport']['routeTemplate'])->toBe(str_repeat($case['expectedRouteTemplate'], $repeat));
})->with(fn (): array => array_combine(
    array_column(conformanceFixture()['routeNormalizationCases'], 'name'),
    array_map(fn (array $case): array => [$case], conformanceFixture()['routeNormalizationCases']),
));

it('never serializes raw payload values or unhashed identifiers', function (): void {
    $builder = new EnvelopeBuilder;
    $envelope = $builder->build(
        Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.candidate_results',
            'sw_ing_'.str_repeat('s', 43),
        ),
        new Observation(
            operation: Operation::inboundWebhook('/webhooks/candidates'),
            statusCode: 202,
            durationMs: 12,
            payload: JsonValue::decode('{"email":"person@example.com","password":"secret"}'),
            correlation: ['sourceEventId' => 'provider-secret-id'],
        ),
        new RedactionPolicy('privacy-v1', 'tenant-hash-key'),
    );
    $serialized = json_encode($envelope, JSON_THROW_ON_ERROR);

    expect($serialized)->not->toContain('person@example.com');
    expect($serialized)->not->toContain('secret');
    expect($serialized)->not->toContain('provider-secret-id');
    expect($serialized)->not->toContain('sw_ing_');
});
