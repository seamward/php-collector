<?php

declare(strict_types=1);

namespace Seamward\Collector\Shipping;

final readonly class ShippingResponse
{
    public function __construct(public int $status, public string $body = '') {}
}
