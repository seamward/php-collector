<?php

declare(strict_types=1);

namespace Seamward\Collector\Observation;

use Closure;

/**
 * Stable description of one outgoing provider operation. Define it once in
 * application code and pass it at every call site.
 *
 * Extractors return null to defer to the built-in reading, or an array with
 * any of these keys:
 *  - statusCode (int): the actual HTTP status; omit it when it cannot be established
 *  - noResponse (bool): true only when no HTTP response was received
 *  - payload (mixed): response body used locally for shape-only fingerprinting
 *  - accepted (bool): overrides the acceptance derived from the status
 */
final readonly class CallOperation
{
    /**
     * @param  (Closure(mixed): (array<string, mixed>|null))|null  $extract
     * @param  (Closure(\Throwable): (array<string, mixed>|null))|null  $extractError
     */
    public function __construct(
        public Operation $operation,
        public ?Closure $extract = null,
        public ?Closure $extractError = null,
        public ?string $businessObjectType = null,
        public ?string $eventType = null,
    ) {}

    /**
     * @param  string  $routeTemplate  Stable template such as "/v1/payment_intents/{id}"; never a concrete URL.
     * @param  (Closure(mixed): (array<string, mixed>|null))|null  $extract
     * @param  (Closure(\Throwable): (array<string, mixed>|null))|null  $extractError
     */
    public static function http(
        string $method,
        string $routeTemplate,
        string $payloadLocation = 'response',
        ?string $businessObjectType = null,
        ?string $eventType = null,
        ?Closure $extract = null,
        ?Closure $extractError = null,
    ): self {
        return new self(
            Operation::outboundHttp($method, $routeTemplate, $payloadLocation),
            $extract,
            $extractError,
            $businessObjectType,
            $eventType,
        );
    }
}
