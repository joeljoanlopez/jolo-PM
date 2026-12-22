<?php

declare(strict_types=1);

namespace App\Infrastructure\GitHub;

use App\Domain\Exception\RepositoryNotAccessible;
use App\Domain\Exception\SourceUnavailable;
use App\Domain\Model\Branch;
use App\Domain\Model\FileRef;
use App\Domain\Model\Message;
use App\Domain\Model\PullRequest;
use App\Domain\Model\RepositoryInfo;
use App\Domain\Port\SourceHost;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Adaptador de SourceHost sobre la API REST de GitHub.
 * Doc: https://docs.github.com/en/rest
 */
final class GitHubSourceHost implements SourceHost
{
    /** GitHub corta la lista de ficheros de una PR en 3000 (30 páginas de 100). */
    private const MAX_PAGES = 30;

    /**
     * @param string $token el de los propietarios que no están en $ownerTokens
     * @param array<string, string> $ownerTokens propietario en minúsculas => token
     */
    public function __construct(
        private readonly Http $http,
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $baseUrl = 'https://api.github.com',
        #[\SensitiveParameter] private readonly array $ownerTokens = [],
    ) {
    }

    public function repository(string $owner, string $name): RepositoryInfo
    {
        $repo = $this->get($owner, "/repos/$owner/$name", self::resource('repository', $owner, $name))->json();

        return $this->toRepositoryInfo($repo);
    }

    public function accessibleRepositories(): array
    {
        // Las claves numéricas de un array PHP son int: un propietario puede llamarse "123".
        $owners = array_map(strval(...), array_keys($this->ownerTokens));
        if ($this->token !== '' || $owners === []) {
            array_unshift($owners, null);
        }

        $repositories = [];
        $failures = [];
        foreach ($owners as $owner) {
            try {
                $items = $this->getAllPages($owner, '/user/repos', [
                    'affiliation' => 'owner,collaborator,organization_member',
                    'sort' => 'full_name',
                ], new Message('resource.repositories'));
            } catch (SourceUnavailable $e) {
                // Un token caducado no debe ocultar los repos de los demás.
                $failures[] = $e;
                Log::warning('No se pueden listar los repos de un token de GitHub', [
                    'owner' => $owner ?? 'GITHUB_TOKEN',
                    'error' => $e->getMessage(),
                ]);
                continue;
            }
            foreach ($items as $item) {
                $repository = $this->toRepositoryInfo($item);
                $repositories[$repository->fullName()] = $repository;
            }
        }

        if (count($failures) === count($owners)) {
            throw $failures[0];
        }

        return array_values($repositories);
    }

    public function markdownFiles(string $owner, string $name, string $branch): array
    {
        $tree = $this->get(
            $owner,
            "/repos/$owner/$name/git/trees/" . rawurlencode($branch),
            self::resource('branch', $owner, $name, ['branch' => $branch]),
            ['recursive' => '1'],
        )->json();

        $files = [];
        foreach ($tree['tree'] ?? [] as $entry) {
            if (($entry['type'] ?? null) === 'blob' && preg_match('/\.(md|markdown)$/i', $entry['path'])) {
                $files[] = new FileRef($entry['path'], $entry['sha']);
            }
        }

        return $files;
    }

    public function blob(string $owner, string $name, string $sha): string
    {
        $blob = $this->get(
            $owner,
            "/repos/$owner/$name/git/blobs/$sha",
            self::resource('blob', $owner, $name, ['sha' => $sha]),
        )->json();
        if (($blob['encoding'] ?? '') !== 'base64') {
            return (string) ($blob['content'] ?? '');
        }

        return (string) base64_decode(str_replace("\n", '', (string) $blob['content']), true);
    }

    public function openPullRequests(string $owner, string $name, string $base): array
    {
        $items = $this->getAllPages(
            $owner,
            "/repos/$owner/$name/pulls",
            ['state' => 'open', 'base' => $base],
            self::resource('pulls', $owner, $name),
        );

        return array_map(static fn (array $pr) => new PullRequest(
            number: (int) $pr['number'],
            title: (string) $pr['title'],
            url: (string) $pr['html_url'],
            draft: (bool) ($pr['draft'] ?? false),
            headSha: (string) $pr['head']['sha'],
            // La rama de una PR desde un fork no es una rama de este repo.
            headRef: ($pr['head']['repo']['full_name'] ?? null) === "$owner/$name"
                ? (string) $pr['head']['ref']
                : null,
        ), $items);
    }

    public function pullRequestFiles(string $owner, string $name, int $number): array
    {
        $items = $this->getAllPages(
            $owner,
            "/repos/$owner/$name/pulls/$number/files",
            [],
            self::resource('pull', $owner, $name, ['number' => $number]),
        );

        $files = [];
        foreach ($items as $file) {
            // Un fichero borrado en la PR no tiene versión que leer.
            if (($file['status'] ?? '') !== 'removed' && !empty($file['sha'])) {
                $files[] = new FileRef($file['filename'], $file['sha']);
            }
        }

        return $files;
    }

    public function branches(string $owner, string $name): array
    {
        $items = $this->getAllPages(
            $owner,
            "/repos/$owner/$name/branches",
            [],
            self::resource('branches', $owner, $name),
        );

        return array_map(
            static fn (array $branch) => new Branch((string) $branch['name'], (string) $branch['commit']['sha']),
            $items,
        );
    }

    public function commitDate(string $owner, string $name, string $sha): \DateTimeImmutable
    {
        $commit = $this->get(
            $owner,
            "/repos/$owner/$name/git/commits/$sha",
            self::resource('commit', $owner, $name, ['sha' => $sha]),
        )->json();

        return new \DateTimeImmutable((string) ($commit['committer']['date'] ?? $commit['author']['date'] ?? 'now'));
    }

    public function branchFiles(string $owner, string $name, string $base, string $branch): array
    {
        // Compara desde el ancestro común (tres puntos), como hace una PR. Con
        // paginación, la primera página trae todos los ficheros (hasta 300) y
        // solo un commit: no hacen falta los demás.
        $comparison = $this->get(
            $owner,
            "/repos/$owner/$name/compare/" . rawurlencode($base) . '...' . rawurlencode($branch),
            self::resource('compare', $owner, $name, ['branch' => $branch]),
            ['per_page' => '1'],
        )->json();

        $files = [];
        foreach ($comparison['files'] ?? [] as $file) {
            if (($file['status'] ?? '') !== 'removed' && !empty($file['sha'])) {
                $files[] = new FileRef($file['filename'], $file['sha']);
            }
        }

        return $files;
    }

    /** @param array<string, mixed> $repo */
    private function toRepositoryInfo(array $repo): RepositoryInfo
    {
        return new RepositoryInfo(
            owner: (string) $repo['owner']['login'],
            name: (string) $repo['name'],
            defaultBranch: (string) $repo['default_branch'],
            private: (bool) $repo['private'],
            htmlUrl: (string) $repo['html_url'],
            description: $repo['description'] ?? null,
        );
    }

    /**
     * Sigue la cabecera `Link: <…>; rel="next"` hasta la última página.
     *
     * @param array<string, string> $query
     * @return list<array<string, mixed>>
     */
    private function getAllPages(?string $owner, string $path, array $query, Message $what): array
    {
        $items = [];
        $url = $this->baseUrl . $path;
        $query += ['per_page' => '100'];

        for ($page = 0; $url !== null && $page < self::MAX_PAGES; $page++) {
            $response = $this->send($owner, $url, $query, $what);
            array_push($items, ...$response->json());
            $url = self::nextPage($response->header('Link'));
            // La URL de "next" ya lleva todos los parámetros.
            $query = [];
        }

        return $items;
    }

    /** @param array<string, string> $query */
    private function get(string $owner, string $path, Message $what, array $query = []): Response
    {
        return $this->send($owner, $this->baseUrl . $path, $query, $what);
    }

    /**
     * @param ?string $owner null para usar el token por defecto
     * @param array<string, string> $query
     */
    private function send(?string $owner, string $url, array $query, Message $what): Response
    {
        $ownerToken = $owner === null ? null : $this->ownerTokens[strtolower($owner)] ?? null;
        $token = $ownerToken ?? $this->token;
        if ($token === '') {
            throw $owner === null || $this->ownerTokens === []
                ? SourceUnavailable::missingToken()
                : SourceUnavailable::ownerTokenMissing($owner);
        }

        try {
            // Sin query explícita: pasar [] haría que Guzzle borrase la que ya
            // trae la URL (la de "next" en la paginación).
            $response = $query === []
                ? $this->client($token)->get($url)
                : $this->client($token)->get($url, $query);
        } catch (ConnectionException $e) {
            throw SourceUnavailable::connectionFailed($e->getMessage(), $e);
        }

        if ($response->successful()) {
            return $response;
        }

        $message = (string) ($response->json('message') ?? $response->reason());
        throw match (true) {
            $response->status() === 404 => new RepositoryNotAccessible($what),
            // GitHub responde 422 cuando la rama del árbol no existe.
            $response->status() === 422 => new RepositoryNotAccessible($what),
            $response->status() === 401 => $owner === null || $ownerToken === null
                ? SourceUnavailable::tokenRejected()
                : SourceUnavailable::ownerTokenRejected($owner),
            in_array($response->status(), [403, 429], true) && $response->header('X-RateLimit-Remaining') === '0'
                => SourceUnavailable::rateLimited(),
            default => SourceUnavailable::unexpectedResponse($response->status(), $what, $message),
        };
    }

    private function client(#[\SensitiveParameter] string $token): PendingRequest
    {
        return $this->http
            ->withToken($token)
            ->withHeaders([
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'jolo-PM',
            ])
            ->connectTimeout(5)
            ->timeout(20);
    }

    /** @param array<string, string|int> $params */
    private static function resource(string $kind, string $owner, string $name, array $params = []): Message
    {
        return new Message("resource.$kind", ['repository' => "$owner/$name", ...$params]);
    }

    private static function nextPage(string $link): ?string
    {
        return preg_match('/<([^>]+)>;\s*rel="next"/', $link, $m) ? $m[1] : null;
    }
}
