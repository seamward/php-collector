<?php

declare(strict_types=1);

namespace Seamward\Collector\Configuration;

final class DeploymentContextResolver
{
    private const COMMIT_KEYS = [
        'SEAMWARD_COMMIT_SHA',
        'VERCEL_GIT_COMMIT_SHA',
        'RENDER_GIT_COMMIT',
        'RAILWAY_GIT_COMMIT_SHA',
        'GITHUB_SHA',
    ];

    /**
     * @param  array<string, mixed>  $explicit
     * @param  array<string, mixed>|null  $environment
     * @return array<string, string>
     */
    public static function resolve(array $explicit = [], ?array $environment = null): array
    {
        $environment ??= self::runtimeEnvironment();
        $service = self::label([$explicit['service'] ?? null, $environment['SEAMWARD_SERVICE'] ?? null]);
        $commitCandidates = [$explicit['commitSha'] ?? null];
        foreach (self::COMMIT_KEYS as $key) {
            $commitCandidates[] = $environment[$key] ?? null;
        }
        $commitSha = self::commit($commitCandidates);
        $release = self::label([
            $explicit['release'] ?? null,
            $environment['SEAMWARD_RELEASE'] ?? null,
            $commitSha === null ? null : substr($commitSha, 0, 12),
        ]);

        return array_filter([
            'service' => $service,
            'release' => $release,
            'commitSha' => $commitSha,
        ], fn (?string $value): bool => $value !== null);
    }

    /** @return array<string, string> */
    private static function runtimeEnvironment(): array
    {
        $result = [];
        foreach (['SEAMWARD_SERVICE', 'SEAMWARD_RELEASE', ...self::COMMIT_KEYS] as $key) {
            $value = getenv($key);
            if (is_string($value)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** @param list<mixed> $candidates */
    private static function label(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate)
                && strlen($candidate) >= 1
                && strlen($candidate) <= 128
                && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/+~-]*$/D', $candidate) === 1) {
                return $candidate;
            }
        }

        return null;
    }

    /** @param list<mixed> $candidates */
    private static function commit(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }
            $normalized = strtolower($candidate);
            if (preg_match('/^[a-f0-9]{7,64}$/D', $normalized) === 1) {
                return $normalized;
            }
        }

        return null;
    }
}
