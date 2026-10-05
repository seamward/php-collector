<?php

declare(strict_types=1);

use Seamward\Collector\Buffer\InMemoryBuffer;
use Seamward\Collector\Collector;
use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Configuration\RedactionPolicy;
use Seamward\Collector\Envelope\EnvelopeValidator;
use Seamward\Collector\Observation\Observation;
use Seamward\Collector\Observation\Operation;
use Seamward\Collector\Privacy\CorrelationHasher;
use Seamward\Collector\Privacy\JsonValue;
use Seamward\Collector\Privacy\ValueProfiler;

/** @return array<string, mixed> */
function valueProfileFixture(): array
{
    $path = __DIR__.'/fixtures/collector-conformance-v0.5.json';

    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, mixed> */
function profileAsJson(mixed $profile): array
{
    return json_decode(json_encode($profile, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @param  list<string>  $excludeFields
 * @return array{collector: Collector, transport: FakeTransport}
 */
function profilingCollector(
    ?RedactionPolicy $policy = null,
    string $valueProfile = 'structural',
    array $excludeFields = [],
): array {
    $transport = new FakeTransport;

    return [
        'collector' => Collector::connect(
            connection: Connection::fromCredentials(
                'sw_conn_v1.K7mP4xQ9vT2nW6cR.candidate_results',
                'sw_ing_'.str_repeat('s', 43),
            ),
            transport: $transport,
            buffer: new InMemoryBuffer(1000),
            policy: $policy,
            valueProfile: $valueProfile,
            valueProfileExcludeFields: $excludeFields,
        ),
        'transport' => $transport,
    ];
}

/** @return array<string, mixed> */
function shippedEnvelope(Collector $collector, FakeTransport $transport, mixed $payload): array
{
    $collector->record(new Observation(
        operation: Operation::inboundWebhook('/webhooks/candidate'),
        statusCode: 202,
        durationMs: 4,
        payload: $payload,
    ));
    $collector->flush();
    $body = json_decode($transport->requests[0]->body, true, flags: JSON_THROW_ON_ERROR);

    return $body['envelopes'][0];
}

const PROFILE_PAYLOAD_JSON = <<<'JSON'
{
  "id": "3f2b8c1e-9d4a-4f6b-8c2d-1e5f7a9b0c3d",
  "amount": 1050,
  "currency": "GBP",
  "status": "on_hold",
  "tier": "gold",
  "created": "2026-10-05T10:45:00Z",
  "candidate_email": "ada@acme.example",
  "ssn": "123-45-6789",
  "applicant": { "SSN": "987-65-4321", "Candidate_Email": "bo@acme.example" },
  "lines": [{ "sku": "A-1", "ssn": "111-22-3333" }]
}
JSON;

const PROFILE_SOURCE_VALUES = [
    '3f2b8c1e', '1050', 'GBP', 'on_hold', 'gold', '10:45', 'ada@', 'acme.example',
    '123-45', '987-65', '111-22', 'bo@', 'A-1',
];

const OWN_HASH_KEY = 'customer-held-key-2026-10';

it('labels string formats exactly as the Node collector does', function (array $case): void {
    expect(ValueProfiler::classify($case['value']))->toBe($case['format']);
})->with(function (): array {
    return array_map(fn (array $case): array => [$case], valueProfileFixture()['formatCases']);
});

it('profiles payloads exactly as the Node collector does', function (array $case): void {
    $profile = ValueProfiler::profile(JsonValue::decode($case['json']));

    expect(profileAsJson($profile))->toEqual($case['profile']);
})->with(function (): array {
    $cases = valueProfileFixture()['profileCases'];

    return array_combine(
        array_column($cases, 'name'),
        array_map(fn (array $case): array => [$case], $cases),
    );
});

it('agrees with the shared v0.5 envelope corpus', function (array $case): void {
    $validate = fn () => EnvelopeValidator::assertValid($case['envelope']);
    if ($case['valid']) {
        $validate();
        expect(true)->toBeTrue();
    } else {
        expect($validate)->toThrow(InvalidArgumentException::class);
    }
})->with(function (): array {
    $cases = valueProfileFixture()['cases'];

    return array_combine(
        array_column($cases, 'name'),
        array_map(fn (array $case): array => [$case], $cases),
    );
});

it('encodes an empty profile as an object, not a list', function (): void {
    expect(json_encode(ValueProfiler::profile(JsonValue::decode('{"paid":true}')), JSON_THROW_ON_ERROR))
        ->toBe('{"version":"1","paths":{}}');
});

it('treats associative PHP arrays as objects and lists as arrays', function (): void {
    expect(profileAsJson(ValueProfiler::profile(['amount' => 1050, 'tags' => ['a', 'bb']])))
        ->toEqual([
            'version' => '1',
            'paths' => [
                '$.amount' => ['magnitudes' => [3]],
                '$.tags' => ['arrayLengths' => [2]],
                '$.tags[]' => ['formats' => ['other'], 'stringLengths' => [1, 2]],
            ],
        ]);
});

it('describes whole floats, large integers, and numeric keys like Node', function (): void {
    $paths = profileAsJson(ValueProfiler::profile(JsonValue::decode(
        '{"a":10.0,"b":999999999999999999,"c":-0.0,"0":7,"d":1e-30}',
    )))['paths'];

    expect($paths)->toEqual([
        '$.0' => ['magnitudes' => [0]],
        '$.a' => ['magnitudes' => [1]],
        // Read as a double, as JavaScript reads it: 1e18.
        '$.b' => ['magnitudes' => [18]],
        '$.c' => ['zero' => true],
        '$.d' => ['magnitudes' => [-9], 'fraction' => true],
    ]);
});

it('stops at the path limit and says so', function (): void {
    $wide = [];
    for ($index = 0; $index < 306; $index++) {
        $wide[sprintf('field_%04d', $index)] = $index;
    }
    $profile = profileAsJson(ValueProfiler::profile($wide));

    expect($profile['paths'])->toHaveCount(256)
        ->and($profile['truncated'])->toBeTrue()
        ->and(array_key_last($profile['paths']))->toBe('$.field_0255');
});

it('sends a structural profile in a v0.5 envelope by default', function (): void {
    ['collector' => $collector, 'transport' => $transport] = profilingCollector(
        new RedactionPolicy(dropFields: ['ssn'], hashFields: ['candidate_email']),
    );

    $envelope = shippedEnvelope($collector, $transport, JsonValue::decode(PROFILE_PAYLOAD_JSON));

    expect($envelope['envelopeVersion'])->toBe('0.5')
        ->and($envelope['payload']['valueProfile'])->toEqual([
            'version' => '1',
            'paths' => [
                '$.amount' => ['magnitudes' => [3]],
                '$.created' => ['formats' => ['iso-datetime'], 'stringLengths' => [20]],
                '$.currency' => ['formats' => ['currency-code'], 'stringLengths' => [2]],
                '$.id' => ['formats' => ['uuid'], 'stringLengths' => [20]],
                '$.lines' => ['arrayLengths' => [1]],
                '$.lines[].sku' => ['formats' => ['other'], 'stringLengths' => [2]],
                '$.status' => ['formats' => ['other'], 'stringLengths' => [5]],
                '$.tier' => ['formats' => ['other'], 'stringLengths' => [2]],
            ],
        ])
        ->and($collector->stats()['profileErrors'])->toBe(0);
    EnvelopeValidator::assertValid($envelope);
});

it('never describes a redacted field, in any letter case or at any depth', function (string $level): void {
    ['collector' => $collector, 'transport' => $transport] = profilingCollector(
        new RedactionPolicy(hashKey: OWN_HASH_KEY, dropFields: ['ssn'], hashFields: ['candidate_email']),
        $level,
    );

    $paths = array_keys(shippedEnvelope(
        $collector,
        $transport,
        JsonValue::decode(PROFILE_PAYLOAD_JSON),
    )['payload']['valueProfile']['paths']);

    $matching = static fn (string $pattern): array => array_values(array_filter(
        $paths,
        static fn (int|string $path): bool => preg_match($pattern, (string) $path) === 1,
    ));

    expect($matching('/ssn|email/i'))->toBe([])
        ->and($matching('/\\A\\$\\.applicant/'))->toBe([]);
})->with(['structural', 'full']);

it('sends no value from the payload at any level', function (string $level): void {
    ['collector' => $collector, 'transport' => $transport] = profilingCollector(
        new RedactionPolicy(hashKey: OWN_HASH_KEY, dropFields: ['ssn'], hashFields: ['candidate_email']),
        $level,
    );
    $collector->record(new Observation(
        operation: Operation::inboundWebhook('/webhooks/candidate'),
        statusCode: 202,
        durationMs: 4,
        payload: JsonValue::decode(PROFILE_PAYLOAD_JSON),
    ));
    $collector->flush();

    foreach (PROFILE_SOURCE_VALUES as $value) {
        expect($transport->requests[0]->body)->not->toContain($value);
    }
    expect($transport->requests[0]->body)->not->toContain(OWN_HASH_KEY);
})->with(['structural', 'full']);

it('hashes short free-form values with your key at the full level', function (): void {
    ['collector' => $collector, 'transport' => $transport] = profilingCollector(
        new RedactionPolicy(hashKey: OWN_HASH_KEY),
        'full',
        ['TIER'],
    );

    $paths = shippedEnvelope(
        $collector,
        $transport,
        JsonValue::decode(PROFILE_PAYLOAD_JSON),
    )['payload']['valueProfile']['paths'];

    expect($paths['$.status']['valueHashes'])->toBe([CorrelationHasher::hash('on_hold', OWN_HASH_KEY)])
        ->and($paths['$.currency']['valueHashes'])->toBe([CorrelationHasher::hash('GBP', OWN_HASH_KEY)])
        ->and($paths['$.id'])->not->toHaveKey('valueHashes')
        ->and($paths['$.created'])->not->toHaveKey('valueHashes')
        // Excluded by name: labels stay, hashes do not.
        ->and($paths['$.tier'])->toBe(['formats' => ['other'], 'stringLengths' => [2]]);
});

it('refuses to hash field values with a key Seamward could work out', function (?RedactionPolicy $policy): void {
    expect(fn () => profilingCollector($policy, 'full'))
        ->toThrow(InvalidArgumentException::class, 'requires your own hash key');
})->with([
    'no policy' => [null],
    'a policy without a hash key' => [new RedactionPolicy(version: 'app-v1')],
]);

it('sends v0.4 with no profile when switched off or given an unknown level', function (string $level): void {
    ['collector' => $collector, 'transport' => $transport] = profilingCollector(null, $level);

    $envelope = shippedEnvelope($collector, $transport, (object) ['amount' => 1050]);

    expect($envelope['envelopeVersion'])->toBe('0.4')
        ->and($envelope['payload'])->not->toHaveKey('valueProfile');
})->with(['off', 'everything']);

it('sends no profile for a payload that was not inspected', function (): void {
    ['collector' => $collector, 'transport' => $transport] = profilingCollector();
    $collector->record(new Observation(
        operation: Operation::outboundHttp('GET', '/v1/status'),
        statusCode: 200,
        durationMs: 4,
        payload: null,
        payloadInspected: false,
    ));
    $collector->flush();
    $envelope = json_decode($transport->requests[0]->body, true, flags: JSON_THROW_ON_ERROR)['envelopes'][0];

    expect($envelope['envelopeVersion'])->toBe('0.4')
        ->and($envelope['payload']['schemaInspected'])->toBeFalse()
        ->and($envelope['payload'])->not->toHaveKey('valueProfile');
});

it('fails open: a profile that cannot be built costs the profile, not the observation', function (): void {
    // A malformed policy entry breaks field matching and nothing else.
    ['collector' => $collector, 'transport' => $transport] = profilingCollector(
        // @phpstan-ignore argument.type (deliberately malformed)
        new RedactionPolicy(dropFields: [['not', 'a', 'string']]),
    );

    $envelope = shippedEnvelope($collector, $transport, (object) ['amount' => 1050]);

    expect($envelope['envelopeVersion'])->toBe('0.4')
        ->and($envelope['payload'])->not->toHaveKey('valueProfile')
        ->and($collector->stats())->toMatchArray(['profileErrors' => 1, 'buildErrors' => 0]);
});
