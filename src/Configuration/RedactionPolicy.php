<?php

declare(strict_types=1);

namespace Seamward\Collector\Configuration;

final readonly class RedactionPolicy
{
    /**
     * @param  list<string>  $dropFields
     * @param  list<string>  $hashFields
     */
    public function __construct(
        public string $version = 'shape-only-v1',
        public string $hashKey = '',
        public ?string $hashNamespace = null,
        public array $dropFields = [],
        public array $hashFields = [],
    ) {}
}
