<?php

declare(strict_types=1);

namespace Seamward\Collector\Privacy;

final class JsonValue
{
    public static function decode(string $json): mixed
    {
        return json_decode($json, associative: false, flags: JSON_THROW_ON_ERROR);
    }
}
