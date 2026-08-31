<?php

declare(strict_types=1);

namespace Seamward\Collector\Configuration;

use InvalidArgumentException;

final readonly class Connection
{
    private const DEFAULT_ENDPOINT = 'https://api.seamward.com/ingest';

    private function __construct(
        public string $connectionKey,
        public string $ingestToken,
        public string $integrationKey,
        public string $endpoint,
    ) {}

    public static function fromCredentials(
        string $connectionKey,
        string $ingestToken,
        string $endpoint = self::DEFAULT_ENDPOINT,
    ): self {
        if (preg_match('/^sw_conn_v1\.([A-Za-z0-9_-]{16,24})\.[A-Za-z0-9_-]{1,124}$/', $connectionKey, $matches) !== 1) {
            throw new InvalidArgumentException('Invalid Seamward connection key.');
        }

        if (preg_match('/^sw_ing_[A-Za-z0-9_-]{43}$/', $ingestToken) !== 1) {
            throw new InvalidArgumentException('Invalid Seamward ingest token.');
        }

        $parts = parse_url($endpoint);
        $isLocal = isset($parts['host']) && in_array($parts['host'], ['localhost', '127.0.0.1', '::1'], true);
        if (! isset($parts['scheme'], $parts['host']) || ($parts['scheme'] !== 'https' && ! $isLocal)) {
            throw new InvalidArgumentException('The Seamward ingest endpoint must use HTTPS, except for localhost.');
        }

        return new self($connectionKey, $ingestToken, 'sw_int_'.$matches[1], rtrim($endpoint, '/'));
    }
}
