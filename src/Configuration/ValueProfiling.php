<?php

declare(strict_types=1);

namespace Seamward\Collector\Configuration;

/**
 * How much the collector describes about field values.
 *
 * "structural" sends a format label, magnitude bands and length bands, never
 * a value. "full" adds keyed hashes of short free-form values and requires a
 * hash key only you hold. "off" sends no profile. Anything unrecognised is
 * treated as "off": a typo must never send more than intended.
 */
final readonly class ValueProfiling
{
    public const OFF = 'off';

    public const STRUCTURAL = 'structural';

    public const FULL = 'full';

    public string $level;

    /** @var list<string> */
    public array $excludeFields;

    /** @param  array<mixed>  $excludeFields  with "full": field names whose values are never hashed */
    public function __construct(string $level = self::STRUCTURAL, array $excludeFields = [])
    {
        $this->level = in_array($level, [self::STRUCTURAL, self::FULL], true) ? $level : self::OFF;
        $this->excludeFields = array_values(array_filter($excludeFields, is_string(...)));
    }

    public function enabled(): bool
    {
        return $this->level !== self::OFF;
    }
}
