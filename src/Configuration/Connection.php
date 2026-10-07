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
        /** Set for a service token: the name this service gives the connection. */
        public ?string $connectionName = null,
    ) {}

    /**
     * A connection reported with a service ingest token. One token covers
     * every connection the service names, in the mode it was issued for, so
     * the same name works in Test and Live.
     */
    public static function forService(
        string $ingestToken,
        string $connectionName,
        string $endpoint = self::DEFAULT_ENDPOINT,
    ): self {
        if (! self::isServiceToken($ingestToken)) {
            throw new InvalidArgumentException('Invalid Seamward service ingest token.');
        }
        if (strlen($connectionName) < 2
            || strlen($connectionName) > 64
            || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $connectionName) !== 1) {
            throw new InvalidArgumentException('Invalid Seamward connection name.');
        }

        // The collector never learns an Integration key under a service token.
        // The server resolves the connection from the token and the name.
        return new self('', $ingestToken, 'sw_int_service_scoped_0000', self::endpoint($endpoint), $connectionName);
    }

    /** Checks the format and the CRC-32 checksum, without a network call. */
    public static function isServiceToken(string $token): bool
    {
        if (preg_match('/^sw_svc_v1\.[A-Za-z0-9]{12,16}\.[A-Za-z0-9_-]{43}[0-9A-Za-z]{6}$/', $token) !== 1) {
            return false;
        }
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $value = crc32(substr($token, 0, -6));
        $checksum = '';
        for ($index = 0; $index < 6; $index++) {
            $checksum = $alphabet[$value % 62].$checksum;
            $value = intdiv($value, 62);
        }

        return hash_equals($checksum, substr($token, -6));
    }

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

        return new self($connectionKey, $ingestToken, 'sw_int_'.$matches[1], self::endpoint($endpoint));
    }

    private static function endpoint(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        $isLocal = isset($parts['host']) && in_array($parts['host'], ['localhost', '127.0.0.1', '::1'], true);
        if (! isset($parts['scheme'], $parts['host']) || ($parts['scheme'] !== 'https' && ! $isLocal)) {
            throw new InvalidArgumentException('The Seamward ingest endpoint must use HTTPS, except for localhost.');
        }

        return rtrim($endpoint, '/');
    }
}
