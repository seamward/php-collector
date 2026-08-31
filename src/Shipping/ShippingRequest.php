<?php

declare(strict_types=1);

namespace Seamward\Collector\Shipping;

final readonly class ShippingRequest
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $endpoint,
        public array $headers,
        public string $body,
    ) {}
}
