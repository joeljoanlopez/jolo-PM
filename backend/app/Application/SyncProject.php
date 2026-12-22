<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Exception\DomainException;
use App\Domain\Model\Board;
use App\Domain\Model\Branch;
use App\Domain\Model\FileRef;
use App\Domain\Model\ParsedDocument;
use App\Domain\Model\Project;
use App\Domain\Model\PullRequest;
use App\Domain\Port\BoardStore;
use App\Domain\Port\ProjectRepository;
use App\Domain\Port\SourceHost;
use App\Domain\Service\BoardBuilder;
use App\Domain\Service\GlobMatcher;
use App\Domain\Service\MarkdownTaskParser;

/**
 * Recalcula el tablero de un proyecto a partir de GitHub y lo guarda.
 *
 * Si algo falla se guarda el error y se relanza, pero el tablero anterior se
 * conserva: es mejor ver datos de hace un rato que una pantalla vacía.
 */
final class SyncProject
{
    /**
     * @param int $branchLookbackDays ramas sin PR con commits en estos días; 0 = no mirar ramas
     * @param int $branchLimit como mucho tantas ramas por proyecto, las más recientes
     */
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly SourceHost $source,
        private readonly BoardStore $boards,
        private readonly MarkdownTaskParser $parser,
        private readonly BoardBuilder $builder,
        private readonly int $branchLookbackDays = 14,
        private readonly int $branchLimit = 10,
    ) {
    }

    public function execute(int $projectId): Board
    {
        $project = $this->projects->get($projectId);
        $now = new \DateTimeImmutable();

        try {
            $repository = $this->source->repository($project->owner, $project->name);
            $branch = $project->branch ?? $repository->defaultBranch;
            $matcher = new GlobMatcher($project->paths);

            // 1. Tareas de la rama principal.
            $documents = [];
            $mainShas = [];
            foreach ($this->source->markdownFiles($project->owner, $project->name, $branch) as $file) {
                if (!$matcher->matches($file->path)) {
                    continue;
                }
                $documents[$file->path] = $this->parse($project, $file);
                $mainShas[$file->path] = $file->sha;
            }

            // 2. Versión de esos ficheros en cada PR abierta que los toca, y de
            //    los que crea si casan con las rutas del proyecto.
            $pullRequests = $this->source->openPullRequests($project->owner, $project->name, $branch);
            $versions = [];
            foreach ($pullRequests as $pr) {
                foreach ($this->source->pullRequestFiles($project->owner, $project->name, $pr->number) as $file) {
                    if (!isset($documents[$file->path]) && !$matcher->matches($file->path)) {
                        continue;
                    }
                    $versions[$file->path][] = ['pr' => $pr, 'document' => $this->parse($project, $file)];
                }
            }

            // 3. Versión de los ficheros de la principal en las ramas recientes sin PR.
            $branchVersions = [];
            foreach ($this->recentBranches($project, $branch, $pullRequests, $now) as $recent) {
                $files = $this->source->branchFiles($project->owner, $project->name, $branch, $recent->name);
                foreach ($files as $file) {
                    if (!isset($documents[$file->path]) || $mainShas[$file->path] === $file->sha) {
                        continue;
                    }
                    $branchVersions[$file->path][] = ['branch' => $recent, 'document' => $this->parse($project, $file)];
                }
            }

            $board = $this->builder->build(
                $repository->htmlUrl,
                $branch,
                array_values($documents),
                $versions,
                $now,
                $project->groupBy,
                $branchVersions,
            );
        } catch (DomainException $e) {
            $this->boards->saveError($projectId, $e->reason, new \DateTimeImmutable());
            throw $e;
        }

        $this->boards->saveBoard($projectId, $board);

        return $board;
    }

    /**
     * Ramas con commits en los últimos días que no son la principal ni tienen
     * PR abierta, las más recientes primero y hasta el límite. La fecha de cada
     * punta se pide una vez por SHA (la caché la guarda); de las demás ramas no
     * se lee nada más.
     *
     * @param list<PullRequest> $pullRequests
     * @return list<Branch>
     */
    private function recentBranches(Project $project, string $main, array $pullRequests, \DateTimeImmutable $now): array
    {
        if ($this->branchLookbackDays <= 0 || $this->branchLimit <= 0) {
            return [];
        }

        $withPr = [$main => true];
        foreach ($pullRequests as $pr) {
            if ($pr->headRef !== null) {
                $withPr[$pr->headRef] = true;
            }
        }
        $since = $now->modify("-{$this->branchLookbackDays} days");

        $recent = [];
        foreach ($this->source->branches($project->owner, $project->name) as $branch) {
            if (isset($withPr[$branch->name])) {
                continue;
            }
            $date = $this->source->commitDate($project->owner, $project->name, $branch->headSha);
            if ($date >= $since) {
                $recent[] = $branch->withLastCommitAt($date);
            }
        }
        usort($recent, static fn (Branch $a, Branch $b) => $b->lastCommitAt <=> $a->lastCommitAt);

        return array_slice($recent, 0, $this->branchLimit);
    }

    private function parse(Project $project, FileRef $file): ParsedDocument
    {
        return $this->parser->parse($file->path, $this->source->blob($project->owner, $project->name, $file->sha));
    }
}
