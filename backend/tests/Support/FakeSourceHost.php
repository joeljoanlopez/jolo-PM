<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Exception\RepositoryNotAccessible;
use App\Domain\Model\Branch;
use App\Domain\Model\FileRef;
use App\Domain\Model\Message;
use App\Domain\Model\PullRequest;
use App\Domain\Model\RepositoryInfo;
use App\Domain\Port\SourceHost;

/** SourceHost en memoria: un único repo `o/r` con rama `main`. */
final class FakeSourceHost implements SourceHost
{
    /** @var array<string, string> ruta => markdown en main */
    public array $files = [];

    /** @var array<int, array{pr: PullRequest, files: array<string, string>}> */
    public array $pullRequests = [];

    /** @var array<string, array{files: array<string, string>, date: \DateTimeImmutable}> ramas sin contar main */
    public array $branches = [];

    /** @var list<string> */
    public array $blobRequests = [];

    /** Cuántas veces se ha listado el árbol: una por sincronización. */
    public int $treeRequests = 0;

    /** @var list<string> */
    public array $commitRequests = [];

    /** @var list<string> */
    public array $branchFileRequests = [];

    public function repository(string $owner, string $name): RepositoryInfo
    {
        if ("$owner/$name" !== 'o/r') {
            throw new RepositoryNotAccessible(new Message('resource.repository', ['repository' => "$owner/$name"]));
        }

        return new RepositoryInfo('o', 'r', 'main', true, 'https://github.com/o/r');
    }

    public function accessibleRepositories(): array
    {
        return [$this->repository('o', 'r')];
    }

    public function markdownFiles(string $owner, string $name, string $branch): array
    {
        $this->treeRequests++;

        return array_map(fn ($path) => new FileRef($path, sha1($this->files[$path])), array_keys($this->files));
    }

    public function blob(string $owner, string $name, string $sha): string
    {
        $this->blobRequests[] = $sha;
        $sets = [
            $this->files,
            ...array_column($this->pullRequests, 'files'),
            ...array_column($this->branches, 'files'),
        ];
        foreach ($sets as $set) {
            foreach ($set as $content) {
                if (sha1($content) === $sha) {
                    return $content;
                }
            }
        }
        throw new RepositoryNotAccessible(
            new Message('resource.blob', ['sha' => $sha, 'repository' => "$owner/$name"]),
        );
    }

    public function openPullRequests(string $owner, string $name, string $base): array
    {
        return array_column($this->pullRequests, 'pr');
    }

    public function pullRequestFiles(string $owner, string $name, int $number): array
    {
        $files = $this->pullRequests[$number]['files'] ?? [];

        return array_map(fn ($path) => new FileRef($path, sha1($files[$path])), array_keys($files));
    }

    public function branches(string $owner, string $name): array
    {
        $branches = [new Branch('main', 'head-main')];
        foreach (array_keys($this->branches) as $branch) {
            $branches[] = new Branch($branch, 'head-' . $branch);
        }

        return $branches;
    }

    public function commitDate(string $owner, string $name, string $sha): \DateTimeImmutable
    {
        $this->commitRequests[] = $sha;

        return $this->branches[substr($sha, 5)]['date'] ?? new \DateTimeImmutable();
    }

    public function branchFiles(string $owner, string $name, string $base, string $branch): array
    {
        $this->branchFileRequests[] = $branch;
        $files = array_diff_assoc($this->branches[$branch]['files'] ?? [], $this->files);

        return array_map(fn ($path) => new FileRef($path, sha1($files[$path])), array_keys($files));
    }

    /**
     * Rama con los ficheros de main más $files, y su último commit hace $daysAgo días.
     *
     * @param array<string, string> $files
     */
    public function pushBranch(string $branch, array $files, int $daysAgo = 0): void
    {
        $this->branches[$branch] = [
            'files' => $files + $this->files,
            'date' => new \DateTimeImmutable("-$daysAgo days"),
        ];
    }

    /** @param array<string, string> $files */
    public function openPullRequest(int $number, array $files, ?string $headRef = null): void
    {
        $this->pullRequests[$number] = [
            'pr' => new PullRequest(
                $number,
                "PR $number",
                "https://github.com/o/r/pull/$number",
                false,
                'sha' . $number,
                $headRef,
            ),
            'files' => $files,
        ];
    }
}
