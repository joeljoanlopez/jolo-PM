<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Model\Board;
use App\Domain\Model\Branch;
use App\Domain\Model\Card;
use App\Domain\Model\CardStatus;
use App\Domain\Model\GroupBy;
use App\Domain\Model\ParsedDocument;
use App\Domain\Model\PullRequest;
use App\Domain\Model\Task;
use App\Domain\Model\TaskState;

/**
 * Convierte los documentos leídos (rama principal + versiones de las PRs
 * abiertas y de las ramas recientes sin PR) en el tablero. Aquí viven todas las
 * reglas de estado; el resto de la app solo mueve datos.
 *
 * - Una casilla sin marcar en la principal y marcada en una PR está en revisión;
 *   marcada solo en una rama sin PR, en curso en esa rama.
 * - Las casillas que solo existen en la versión de una PR son nuevas: se
 *   enseñan con el número de la PR pero no cuentan en el total ni en el
 *   progreso, para no mover columnas por trabajo no aprobado.
 * - Un fichero (o sección) que solo existe en una PR es una tarjeta nueva, en
 *   revisión.
 */
final class BoardBuilder
{
    /**
     * @param list<ParsedDocument> $documents versión de la rama principal
     * @param array<string, list<array{pr: PullRequest, document: ParsedDocument}>> $pullRequestVersions
     *        por ruta, la versión de ese fichero en cada PR abierta que lo toca o lo crea
     * @param array<string, list<array{branch: Branch, document: ParsedDocument}>> $branchVersions
     *        por ruta, la versión de ese fichero en cada rama reciente sin PR que lo toca
     */
    public function build(
        string $repositoryUrl,
        string $branch,
        array $documents,
        array $pullRequestVersions,
        \DateTimeImmutable $now,
        GroupBy $groupBy = GroupBy::File,
        array $branchVersions = [],
    ): Board {
        $main = [];
        foreach ($documents as $document) {
            $main[$document->path] = $document;
        }

        $cards = [];
        foreach (array_unique([...array_keys($main), ...array_keys($pullRequestVersions)]) as $path) {
            $path = (string) $path;
            $fileUrl = $repositoryUrl . '/blob/' . rawurlencode($branch) . '/' . self::encodePath($path);
            $mainGroups = isset($main[$path]) ? $this->groups($main[$path], $groupBy) : [];
            $prGroups = $this->versionGroups(array_map(
                static fn (array $v) => ['source' => $v['pr'], 'document' => $v['document']],
                $pullRequestVersions[$path] ?? [],
            ), $groupBy);
            $branchGroups = $this->versionGroups(array_map(
                static fn (array $v) => ['source' => $v['branch'], 'document' => $v['document']],
                $branchVersions[$path] ?? [],
            ), $groupBy);

            foreach ($mainGroups as $key => $group) {
                $cards[] = $this->card(
                    $key,
                    $group['document'],
                    $prGroups[$key] ?? [],
                    $branchGroups[$key] ?? [],
                    $fileUrl . ($group['anchor'] !== null ? '#' . $group['anchor'] : ''),
                );
            }

            // Ficheros o secciones que solo existen en alguna PR.
            foreach ($prGroups as $key => $versions) {
                if (isset($mainGroups[$key])) {
                    continue;
                }
                $first = $versions[0];
                $url = $repositoryUrl . '/blob/' . rawurlencode($first['source']->headSha)
                    . '/' . self::encodePath($path) . ($first['anchor'] !== null ? '#' . $first['anchor'] : '');
                $empty = new ParsedDocument($path, $first['document']->title, []);
                $cards[] = $this->card($key, $empty, $versions, [], $url, isNew: true);
            }
        }

        // usort es estable: las secciones de un fichero quedan en su orden.
        usort($cards, static fn (Card $a, Card $b) => strnatcasecmp($a->path, $b->path));

        return new Board($branch, $repositoryUrl, $cards, $now);
    }

    /**
     * Reparte las tareas del documento en tarjetas, por clave. Por sección,
     * cada `##` con casillas es una tarjeta titulada `título del fichero/sección`
     * (clave fichero#ancla) y las casillas anteriores al primer `##` van a una
     * con el título del fichero (clave = ruta).
     *
     * @return array<string, array{anchor: ?string, document: ParsedDocument}>
     */
    private function groups(ParsedDocument $document, GroupBy $groupBy): array
    {
        if ($document->tasks === []) {
            return [];
        }
        if ($groupBy === GroupBy::File) {
            return [$document->path => ['anchor' => null, 'document' => $document]];
        }

        $groups = [];
        foreach ($document->tasks as $task) {
            $anchor = $task->chapterAnchor;
            $groups[$anchor ?? ''] ??= [
                'anchor' => $anchor,
                'title' => $task->chapter !== null ? $document->title . '/' . $task->chapter : $document->title,
                'tasks' => [],
            ];
            $groups[$anchor ?? '']['tasks'][] = $task;
        }

        $byKey = [];
        foreach ($groups as $group) {
            $key = $document->path . ($group['anchor'] !== null ? '#' . $group['anchor'] : '');
            $byKey[$key] = [
                'anchor' => $group['anchor'],
                'document' => new ParsedDocument($document->path, $group['title'], $group['tasks']),
            ];
        }

        return $byKey;
    }

    /**
     * Agrupa cada versión de un fichero (de una PR o de una rama) igual que la
     * de la rama principal, para poder comparar tarjeta con tarjeta.
     *
     * @template T of PullRequest|Branch
     * @param list<array{source: T, document: ParsedDocument}> $versions
     * @return array<string, list<array{source: T, anchor: ?string, document: ParsedDocument}>>
     */
    private function versionGroups(array $versions, GroupBy $groupBy): array
    {
        $byKey = [];
        foreach ($versions as $version) {
            foreach ($this->groups($version['document'], $groupBy) as $key => $group) {
                $byKey[$key][] = [
                    'source' => $version['source'],
                    'anchor' => $group['anchor'],
                    'document' => $group['document'],
                ];
            }
        }

        return $byKey;
    }

    /**
     * @param list<array{source: PullRequest, anchor: ?string, document: ParsedDocument}> $prVersions
     * @param list<array{source: Branch, anchor: ?string, document: ParsedDocument}> $branchVersions
     */
    private function card(
        string $key,
        ParsedDocument $document,
        array $prVersions,
        array $branchVersions,
        string $url,
        bool $isNew = false,
    ): Card {
        $checkedInPr = self::checkedKeys($prVersions, static fn (PullRequest $pr) => $pr->number);
        $checkedInBranch = self::checkedKeys($branchVersions, static fn (Branch $b) => $b->name);
        $newTasks = $this->newTasks($document, $prVersions);

        $tasks = [];
        $done = $review = $inBranch = 0;
        $involvedPrs = $involvedBranches = [];

        foreach ($newTasks['after'][''] ?? [] as $new) {
            $tasks[] = $new;
        }
        foreach ($document->tasks as $task) {
            $prs = $branches = [];
            if (!$task->checked) {
                foreach ($prVersions as $version) {
                    $number = $version['source']->number;
                    if (isset($checkedInPr[$number][$task->key])) {
                        $prs[] = $number;
                        $involvedPrs[$number] = $version['source'];
                    }
                }
                // Si ya hay PR, la rama no añade nada: la tarea está en revisión.
                foreach ($prs === [] ? $branchVersions : [] as $version) {
                    $name = $version['source']->name;
                    if (isset($checkedInBranch[$name][$task->key])) {
                        $branches[] = $name;
                        $involvedBranches[$name] = $version['source'];
                    }
                }
            }

            $state = match (true) {
                $task->checked => TaskState::Done,
                $prs !== [] => TaskState::Review,
                $branches !== [] => TaskState::Branch,
                default => TaskState::Pending,
            };
            $done += $state === TaskState::Done ? 1 : 0;
            $review += $state === TaskState::Review ? 1 : 0;
            $inBranch += $state === TaskState::Branch ? 1 : 0;

            $tasks[] = self::taskRow($task, $state, $prs, $branches, false);
            foreach ($newTasks['after'][$task->key] ?? [] as $new) {
                $tasks[] = $new;
            }
        }

        // Las PRs que solo añaden casillas también se enseñan en la tarjeta.
        foreach ($prVersions as $version) {
            if (in_array($version['source']->number, $newTasks['prs'], true)) {
                $involvedPrs[$version['source']->number] = $version['source'];
            }
        }

        ksort($involvedPrs);
        ksort($involvedBranches, SORT_STRING);
        $total = count($document->tasks);

        return new Card(
            key: $key,
            path: $document->path,
            title: $document->title,
            url: $url,
            status: $isNew ? CardStatus::Review : CardStatus::fromCounts($total, $done, $review, $inBranch),
            total: $total,
            done: $done,
            review: $review,
            tasks: $tasks,
            pullRequests: array_values($involvedPrs),
            branch: $inBranch,
            branches: array_values($involvedBranches),
            isNew: $isNew,
        );
    }

    /**
     * Las casillas que las PRs añaden y no están en la rama principal, colocadas
     * detrás de la última tarea de la principal que las precede en la PR (clave
     * '' = antes de la primera). Si dos PRs añaden la misma, sale una vez con
     * los dos números. En 'prs', las PRs que añaden alguna.
     *
     * @param list<array{source: PullRequest, anchor: ?string, document: ParsedDocument}> $prVersions
     * @return array{after: array<string, list<array{
     *     text: string, depth: int, line: int, section: ?string, state: TaskState, prs: list<int>,
     *     branches: list<string>, new: bool
     * }>>, prs: list<int>}
     */
    private function newTasks(ParsedDocument $document, array $prVersions): array
    {
        $existing = $document->tasksByKey();
        /** @var array<string, array{task: Task, prs: list<int>, checked: bool, after: string}> $found */
        $found = [];
        $prs = [];

        foreach ($prVersions as $version) {
            $number = $version['source']->number;
            $after = '';
            foreach ($version['document']->tasks as $task) {
                if (isset($existing[$task->key])) {
                    $after = $task->key;
                    continue;
                }
                $found[$task->key] ??= ['task' => $task, 'prs' => [], 'checked' => false, 'after' => $after];
                if (!in_array($number, $found[$task->key]['prs'], true)) {
                    $found[$task->key]['prs'][] = $number;
                }
                $found[$task->key]['checked'] = $found[$task->key]['checked'] || $task->checked;
                $prs[$number] = $number;
            }
        }

        $after = [];
        foreach ($found as $new) {
            $prList = $new['prs'];
            sort($prList);
            $state = $new['checked'] ? TaskState::Review : TaskState::Pending;
            $after[$new['after']][] = self::taskRow($new['task'], $state, $prList, [], true);
        }

        return ['after' => $after, 'prs' => array_values($prs)];
    }

    /**
     * Para cada fuente (PR o rama), qué claves de tarea quedan marcadas en su versión.
     *
     * @template T of PullRequest|Branch
     * @param list<array{source: T, anchor: ?string, document: ParsedDocument}> $versions
     * @param callable(T): (int|string) $id
     * @return array<int|string, array<string, true>>
     */
    private static function checkedKeys(array $versions, callable $id): array
    {
        $checked = [];
        foreach ($versions as $version) {
            foreach ($version['document']->tasks as $task) {
                if ($task->checked) {
                    $checked[$id($version['source'])][$task->key] = true;
                }
            }
        }

        return $checked;
    }

    /**
     * @param list<int> $prs
     * @param list<string> $branches
     * @return array{
     *     text: string, depth: int, line: int, section: ?string, state: TaskState, prs: list<int>,
     *     branches: list<string>, new: bool
     * }
     */
    private static function taskRow(Task $task, TaskState $state, array $prs, array $branches, bool $new): array
    {
        return [
            'text' => $task->text,
            'depth' => $task->depth,
            'line' => $task->line,
            'section' => $task->section,
            'state' => $state,
            'prs' => $prs,
            'branches' => $branches,
            'new' => $new,
        ];
    }

    private static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
