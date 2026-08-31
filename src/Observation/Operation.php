<?php

declare(strict_types=1);

namespace Seamward\Collector\Observation;

final readonly class Operation
{
    private function __construct(
        public string $direction,
        public string $protocol,
        public string $method,
        public string $routeTemplate,
        public string $payloadLocation,
    ) {}

    public static function inboundWebhook(string $routeTemplate, string $method = 'POST'): self
    {
        return new self('inbound', 'http-webhook', strtoupper($method), $routeTemplate, 'message');
    }

    public static function outboundHttp(string $method, string $routeTemplate, string $payloadLocation = 'response'): self
    {
        return new self('outbound', 'http-api', strtoupper($method), $routeTemplate, $payloadLocation);
    }

    public static function queuePublish(string $queueName): self
    {
        return new self('outbound', 'queue', 'POST', $queueName, 'message');
    }

    public static function queueConsume(string $queueName): self
    {
        return new self('inbound', 'queue', 'POST', $queueName, 'message');
    }

    public static function scheduledFeed(string $feedName, string $direction): self
    {
        return new self($direction, 'scheduled-feed', 'POST', $feedName, 'message');
    }

    /** @param array<string, mixed> $input */
    public static function fromArray(array $input): self
    {
        return new self(
            (string) $input['direction'],
            (string) $input['protocol'],
            strtoupper((string) $input['method']),
            (string) $input['routeTemplate'],
            (string) $input['payloadLocation'],
        );
    }
}
