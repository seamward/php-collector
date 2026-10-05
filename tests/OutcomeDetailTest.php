<?php

declare(strict_types=1);

use Seamward\Collector\Configuration\Connection;
use Seamward\Collector\Configuration\RedactionPolicy;
use Seamward\Collector\Envelope\EnvelopeBuilder;
use Seamward\Collector\Envelope\EnvelopeValidator;
use Seamward\Collector\Observation\Observation;

/** @return list<array<string, mixed>> */
function outcomeCases(): array
{
    $path = __DIR__.'/fixtures/collector-conformance-v0.6.json';

    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['outcomeCases'];
}

/**
 * @param  array<string, mixed>  $outcome
 * @return array<string, mixed>
 */
function envelopeWithOutcome(array $outcome): array
{
    return (new EnvelopeBuilder)->build(
        connection: Connection::fromCredentials(
            'sw_conn_v1.K7mP4xQ9vT2nW6cR.candidate_results',
            'sw_ing_'.str_repeat('s', 43),
        ),
        observation: Observation::fromArray([
            'direction' => 'inbound',
            'protocol' => 'http-webhook',
            'method' => 'POST',
            'routeTemplate' => '/webhooks/payouts',
            'payloadLocation' => 'request',
            'statusCode' => 202,
            'durationMs' => 12,
            'eventType' => 'payout.paid',
            'payload' => ['id' => 'x'],
            'outcome' => $outcome,
        ]),
        policy: new RedactionPolicy(version: 'pol_1', hashKey: str_repeat('k', 32)),
    );
}

it('reports an outcome amount and state as the shared fixture requires', function (array $case): void {
    $envelope = envelopeWithOutcome($case['outcome']);

    expect($envelope['envelopeVersion'])->toBe($case['envelopeVersion'])
        ->and($envelope['outcome'])->toEqual($case['expected']);
    EnvelopeValidator::assertValid($envelope);
})->with(fn (): array => array_map(
    static fn (array $case): array => [$case],
    array_column(outcomeCases(), null, 'name'),
));

it('covers every shared outcome case', function (): void {
    expect(count(outcomeCases()))->toBeGreaterThan(5);
});

it('rejects an amount or a state on an envelope older than v0.6', function (string $field, mixed $value): void {
    $envelope = envelopeWithOutcome(['accepted' => true]);
    expect($envelope['envelopeVersion'])->toBe('0.4');
    $envelope['outcome'][$field] = $value;

    expect(fn () => EnvelopeValidator::assertValid($envelope))->toThrow(InvalidArgumentException::class);
})->with([
    ['amount', ['value' => 1050, 'unit' => 'GBP']],
    ['state', 'paid'],
]);

it('rejects a malformed amount or state on v0.6', function (array $outcome): void {
    $envelope = envelopeWithOutcome(['accepted' => true, 'state' => 'paid']);
    expect($envelope['envelopeVersion'])->toBe('0.6');
    $envelope['outcome'] = ['accepted' => true, ...$outcome];

    expect(fn () => EnvelopeValidator::assertValid($envelope))->toThrow(InvalidArgumentException::class);
})->with([
    [['amount' => ['value' => 1050]]],
    [['amount' => ['value' => '1050', 'unit' => 'GBP']]],
    [['amount' => ['value' => 1050, 'unit' => 'pounds sterling']]],
    [['amount' => ['value' => 1050, 'unit' => 'GBP', 'note' => 'x']]],
    [['amount' => ['value' => 1.0e16, 'unit' => 'GBP']]],
    [['amount' => ['value' => INF, 'unit' => 'GBP']]],
    [['state' => '']],
    [['state' => 'has space']],
    [['state' => str_repeat('x', 65)]],
    [['state' => 3]],
]);
