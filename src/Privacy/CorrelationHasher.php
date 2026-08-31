<?php

declare(strict_types=1);

namespace Seamward\Collector\Privacy;

final class CorrelationHasher
{
    public static function defaultKey(string $ingestToken): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $ingestToken, true)), '+/', '-_'), '=');
    }

    public static function hash(string $value, string $key): string
    {
        return 'sha256:'.hash('sha256', $key.':'.$value);
    }

    public static function namespace(string $key): string
    {
        return 'key:'.substr(hash_hmac('sha256', 'seamward-hash-namespace-v1', $key), 0, 32);
    }
}
