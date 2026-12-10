<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Una tarjeta del tablero: un fichero seguido o, agrupando por sección, un `##`
 * de ese fichero. `key` la identifica de forma estable (ruta, o ruta#ancla).
 *
 * `total`, `done`, `review` y `branch` cuentan solo las tareas de la rama
 * principal: las que añade una PR (`new`) se enseñan pero no cuentan hasta que
 * se fusionan. `isNew` marca la tarjeta de un fichero (o sección) que solo
 * existe en alguna PR.
 */
final class Card implements \JsonSerializable
{
    /**
     * @param list<array{
     *     text: string, depth: int, line: int, section: ?string, state: TaskState, prs: list<int>,
     *     branches: list<string>, new: bool
     * }> $tasks
     * @param list<PullRequest> $pullRequests PRs abiertas que marcan o añaden alguna tarea de la tarjeta
     * @param list<Branch> $branches ramas sin PR que marcan alguna tarea de la tarjeta
     */
    public function __construct(
        public readonly string $key,
        public readonly string $path,
        public readonly string $title,
        public readonly string $url,
        public readonly CardStatus $status,
        public readonly int $total,
        public readonly int $done,
        public readonly int $review,
        public readonly array $tasks,
        public readonly array $pullRequests,
        public readonly int $branch = 0,
        public readonly array $branches = [],
        public readonly bool $isNew = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'key' => $this->key,
            'path' => $this->path,
            'title' => $this->title,
            'url' => $this->url,
            'status' => $this->status->value,
            'new' => $this->isNew,
            'total' => $this->total,
            'done' => $this->done,
            'review' => $this->review,
            'branch' => $this->branch,
            'pullRequests' => $this->pullRequests,
            'branches' => $this->branches,
            'tasks' => array_map(static fn (array $t) => [
                'text' => $t['text'],
                'depth' => $t['depth'],
                'line' => $t['line'],
                'section' => $t['section'],
                'state' => $t['state']->value,
                'prs' => $t['prs'],
                'branches' => $t['branches'],
                'new' => $t['new'],
            ], $this->tasks),
        ];
    }
}
