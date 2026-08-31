<?php

declare(strict_types=1);

namespace Seamward\Collector\Shipping;

final class BatchSigner
{
    public static function sign(string $body, string $secret, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }
}
