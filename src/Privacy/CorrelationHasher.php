<?php

declare(strict_types=1);

namespace Seamward\Collector\Privacy;

final class CorrelationHasher
{
    /**
     * The key used when none is configured. A keyed derivation with its own
     * label, so it is not the token digest the server stores to recognise the
     * token. It is still derived from a token Seamward knows: configure your
     * own hash key for a key Seamward cannot work out.
     */
    public static function defaultKey(string $ingestToken): string
    {
        $digest = hash_hmac('sha256', 'seamward-hash-key-v1', $ingestToken, true);

        return rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');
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
