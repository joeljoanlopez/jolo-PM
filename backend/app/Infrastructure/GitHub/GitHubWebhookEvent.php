<?php

declare(strict_types=1);

namespace App\Infrastructure\GitHub;

use App\Domain\Model\SourceEvent;

/**
 * Traduce un evento de webhook de GitHub a un SourceEvent, o a null si no
 * puede cambiar ningún tablero.
 *
 * - `push` a una rama (no a una etiqueta, y que no sea borrarla): esa rama.
 * - `pull_request` con una acción que cambia lo que se ve: su rama base, y la
 *   anterior si la PR se ha reapuntado a otra.
 */
final class GitHubWebhookEvent
{
    /** Acciones de PR que cambian el tablero; `labeled`, `assigned`… no. */
    private const PULL_REQUEST_ACTIONS = ['opened', 'reopened', 'synchronize', 'closed', 'edited'];

    /** @param array<mixed> $payload */
    public static function toSourceEvent(string $event, array $payload): ?SourceEvent
    {
        $branches = match ($event) {
            'push' => self::pushedBranches($payload),
            'pull_request' => self::pullRequestBranches($payload),
            default => [],
        };
        $repository = self::string($payload, 'repository', 'full_name');
        if ($branches === [] || !str_contains($repository, '/')) {
            return null;
        }
        [$owner, $name] = explode('/', $repository, 2);

        return new SourceEvent($owner, $name, self::string($payload, 'repository', 'default_branch'), $branches);
    }

    /**
     * @param array<mixed> $payload
     * @return list<string>
     */
    private static function pushedBranches(array $payload): array
    {
        $ref = self::string($payload, 'ref');
        if (($payload['deleted'] ?? false) === true || !str_starts_with($ref, 'refs/heads/')) {
            return [];
        }

        return [substr($ref, strlen('refs/heads/'))];
    }

    /**
     * @param array<mixed> $payload
     * @return list<string>
     */
    private static function pullRequestBranches(array $payload): array
    {
        if (!in_array($payload['action'] ?? null, self::PULL_REQUEST_ACTIONS, true)) {
            return [];
        }

        return array_values(array_unique(array_filter([
            self::string($payload, 'pull_request', 'base', 'ref'),
            self::string($payload, 'changes', 'base', 'ref', 'from'),
        ])));
    }

    /** @param array<mixed> $data */
    private static function string(array $data, string ...$keys): string
    {
        foreach ($keys as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return '';
            }
            $data = $data[$key];
        }

        return is_string($data) ? $data : '';
    }
}
