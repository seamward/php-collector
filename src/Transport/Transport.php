<?php

declare(strict_types=1);

namespace Seamward\Collector\Transport;

use Seamward\Collector\Shipping\ShippingRequest;
use Seamward\Collector\Shipping\ShippingResponse;

interface Transport
{
    public function send(ShippingRequest $request): ShippingResponse;
}
