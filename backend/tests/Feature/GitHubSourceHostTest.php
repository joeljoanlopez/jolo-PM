<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Exception\RepositoryNotAccessible;
use App\Domain\Exception\SourceUnavailable;
use App\Infrastructure\GitHub\GitHubSourceHost;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class GitHubSourceHostTest extends TestCase
{
    /** @param array<string, string> $ownerTokens */
    private function host(string $token = 't0ken', array $ownerTokens = []): GitHubSourceHost
    {
        return new GitHubSourceHost($this->app->make(Factory::class), $token, 'https://api.github.test', $ownerTokens);
    }

    /** @return array<string, mixed> */
    private static function repo(string $owner, string $name): array
    {
        return [
            'owner' => ['login' => $owner],
            'name' => $name,
            'default_branch' => 'main',
            'private' => true,
            'html_url' => "https://github.com/$owner/$name",
        ];
    }

    /** @param array<string, mixed> $responses token => respuesta */
    private static function fakeByToken(array $responses): void
    {
        Http::fake(fn (Request $r) => $responses[substr($r->header('Authorization')[0], strlen('Bearer '))]);
    }

    public function test_markdown_files_come_from_recursive_tree(): void
    {
        Http::fake(['api.github.test/repos/o/r/git/trees/*' => Http::response(['tree' => [
            ['path' => 'docs/a.md', 'type' => 'blob', 'sha' => 's1'],
            ['path' => 'docs', 'type' => 'tree', 'sha' => 's2'],
            ['path' => 'src/x.php', 'type' => 'blob', 'sha' => 's3'],
            ['path' => 'NOTES.markdown', 'type' => 'blob', 'sha' => 's4'],
        ]])]);

        $files = $this->host()->markdownFiles('o', 'r', 'feature/x');

        $this->assertSame(['docs/a.md', 'NOTES.markdown'], array_map(fn ($f) => $f->path, $files));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'git/trees/feature%2Fx?recursive=1')
            && $r->hasHeader('Authorization', 'Bearer t0ken'));
    }

    public function test_follows_pagination_links(): void
    {
        Http::fake([
            'api.github.test/repos/o/r/pulls?*page=2*' => Http::response([
                ['number' => 2, 'title' => 'B', 'html_url' => 'u2', 'draft' => true, 'head' => ['sha' => 'h2']],
            ]),
            'api.github.test/repos/o/r/pulls*' => Http::response(
                [['number' => 1, 'title' => 'A', 'html_url' => 'u1', 'draft' => false, 'head' => ['sha' => 'h1']]],
                200,
                ['Link' => '<https://api.github.test/repos/o/r/pulls?state=open&base=main&per_page=100&page=2>; '
                    . 'rel="next"'],
            ),
        ]);

        $prs = $this->host()->openPullRequests('o', 'r', 'main');

        $this->assertSame([1, 2], array_map(fn ($p) => $p->number, $prs));
        $this->assertTrue($prs[1]->draft);
    }

    public function test_blob_is_base64_decoded(): void
    {
        $content = chunk_split(base64_encode("- [x] á\n"), 8, "\n");
        Http::fake(['*' => Http::response(['encoding' => 'base64', 'content' => $content])]);

        $this->assertSame("- [x] á\n", $this->host()->blob('o', 'r', 'abc'));
    }

    public function test_removed_files_in_pr_are_skipped(): void
    {
        Http::fake(['*' => Http::response([
            ['filename' => 'a.md', 'sha' => 's1', 'status' => 'modified'],
            ['filename' => 'b.md', 'sha' => null, 'status' => 'removed'],
        ])]);

        $this->assertSame(['a.md'], array_map(fn ($f) => $f->path, $this->host()->pullRequestFiles('o', 'r', 1)));
    }

    public function test_pr_head_ref_is_kept_only_for_branches_of_the_same_repo(): void
    {
        Http::fake(['*' => Http::response([
            ['number' => 1, 'title' => 'A', 'html_url' => 'u1', 'head' => [
                'sha' => 'h1', 'ref' => 'feature/a', 'repo' => ['full_name' => 'o/r'],
            ]],
            ['number' => 2, 'title' => 'B', 'html_url' => 'u2', 'head' => [
                'sha' => 'h2', 'ref' => 'main', 'repo' => ['full_name' => 'fork/r'],
            ]],
        ])]);

        $prs = $this->host()->openPullRequests('o', 'r', 'main');

        $this->assertSame(['feature/a', null], array_map(fn ($p) => $p->headRef, $prs));
    }

    public function test_branches_with_their_head_commit(): void
    {
        Http::fake(['api.github.test/repos/o/r/branches*' => Http::response([
            ['name' => 'main', 'commit' => ['sha' => 'a1']],
            ['name' => 'feature/x', 'commit' => ['sha' => 'b2']],
        ])]);

        $branches = $this->host()->branches('o', 'r');

        $this->assertSame(['main' => 'a1', 'feature/x' => 'b2'], array_column(
            array_map(fn ($b) => ['n' => $b->name, 's' => $b->headSha], $branches),
            's',
            'n',
        ));
    }

    public function test_commit_date_is_the_committer_date(): void
    {
        Http::fake(['api.github.test/repos/o/r/git/commits/abc' => Http::response([
            'author' => ['date' => '2026-11-01T10:00:00Z'],
            'committer' => ['date' => '2026-12-02T08:30:00Z'],
        ])]);

        $this->assertSame(
            '2026-12-02T08:30:00+00:00',
            $this->host()->commitDate('o', 'r', 'abc')->format(DATE_ATOM),
        );
    }

    public function test_branch_files_come_from_the_comparison_with_the_base(): void
    {
        Http::fake(['api.github.test/repos/o/r/compare/*' => Http::response(['files' => [
            ['filename' => 'docs/a.md', 'sha' => 's1', 'status' => 'modified'],
            ['filename' => 'docs/b.md', 'sha' => null, 'status' => 'removed'],
            ['filename' => 'docs/c.md', 'sha' => 's3', 'status' => 'added'],
        ]])]);

        $files = $this->host()->branchFiles('o', 'r', 'main', 'feature/x');

        $this->assertSame(['docs/a.md' => 's1', 'docs/c.md' => 's3'], array_column(
            array_map(fn ($f) => ['p' => $f->path, 's' => $f->sha], $files),
            's',
            'p',
        ));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'compare/main...feature%2Fx'));
    }

    public function test_not_found_means_not_accessible(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Not Found'], 404)]);

        $this->expectException(RepositoryNotAccessible::class);
        $this->host()->repository('o', 'privado');
    }

    public function test_bad_token_and_missing_token(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Bad credentials'], 401)]);

        try {
            $this->host()->repository('o', 'r');
            $this->fail();
        } catch (SourceUnavailable $e) {
            $this->assertSame('token_rejected', $e->reason->key);
        }

        $this->expectException(SourceUnavailable::class);
        $this->host('')->repository('o', 'r');
    }

    public function test_rate_limit(): void
    {
        Http::fake([
            '*' => Http::response(['message' => 'API rate limit exceeded'], 403, ['X-RateLimit-Remaining' => '0']),
        ]);

        $this->expectExceptionMessage('rate_limited');
        $this->host()->repository('o', 'r');
    }

    public function test_each_owner_uses_its_own_token_and_the_rest_the_default(): void
    {
        self::fakeByToken([
            't0ken' => Http::response(self::repo('yo', 'r')),
            'org-token' => Http::response(self::repo('Mi-Org', 'r')),
            'num-token' => Http::response(self::repo('123', 'r')),
        ]);
        $host = $this->host(ownerTokens: ['mi-org' => 'org-token', '123' => 'num-token']);

        $this->assertSame('yo', $host->repository('yo', 'r')->owner);
        $this->assertSame('Mi-Org', $host->repository('Mi-Org', 'r')->owner);
        $this->assertSame('123', $host->repository('123', 'r')->owner);
    }

    public function test_pagination_keeps_the_owner_token(): void
    {
        Http::fakeSequence()
            ->push([], 200, ['Link' => '<https://api.github.test/repos/mi-org/r/pulls?page=2>; rel="next"'])
            ->push([]);

        $this->host(ownerTokens: ['mi-org' => 'org-token'])->openPullRequests('mi-org', 'r', 'main');

        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $r) => !$r->hasHeader('Authorization', 'Bearer org-token'));
    }

    public function test_branch_reads_use_the_owner_token(): void
    {
        Http::fake(['*' => Http::response([])]);
        $host = $this->host(ownerTokens: ['mi-org' => 'org-token']);

        $host->branches('mi-org', 'r');
        $host->commitDate('mi-org', 'r', 'abc');
        $host->branchFiles('mi-org', 'r', 'main', 'feature');

        Http::assertSentCount(3);
        Http::assertNotSent(fn (Request $r) => !$r->hasHeader('Authorization', 'Bearer org-token'));
    }

    public function test_accessible_repositories_merges_all_tokens_without_duplicates(): void
    {
        self::fakeByToken([
            't0ken' => Http::response([self::repo('yo', 'a'), self::repo('mi-org', 'publico')]),
            'org-token' => Http::response([self::repo('mi-org', 'publico'), self::repo('mi-org', 'privado')]),
        ]);

        $repos = $this->host(ownerTokens: ['mi-org' => 'org-token'])->accessibleRepositories();

        $this->assertSame(
            ['yo/a', 'mi-org/publico', 'mi-org/privado'],
            array_map(fn ($r) => $r->fullName(), $repos),
        );
    }

    public function test_a_rejected_token_does_not_affect_other_owners(): void
    {
        Log::spy();
        self::fakeByToken([
            't0ken' => Http::response([self::repo('yo', 'a')]),
            'caducado' => Http::response(['message' => 'Bad credentials'], 401),
        ]);
        $host = $this->host(ownerTokens: ['mi-org' => 'caducado']);

        $this->assertCount(1, $host->accessibleRepositories());
        Log::shouldHaveReceived('warning')->once();

        try {
            $host->repository('mi-org', 'r');
            $this->fail();
        } catch (SourceUnavailable $e) {
            $this->assertSame('owner_token_rejected', $e->reason->key);
            $this->assertSame(['owner' => 'mi-org'], $e->reason->params);
        }
    }

    public function test_accessible_repositories_fails_when_every_token_fails(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Bad credentials'], 401)]);

        $this->expectExceptionMessage('token_rejected');
        $this->host(ownerTokens: ['mi-org' => 'caducado'])->accessibleRepositories();
    }

    public function test_owner_tokens_work_without_a_default_one(): void
    {
        Http::fake(['*' => Http::response([self::repo('mi-org', 'a')])]);
        $host = $this->host('', ['mi-org' => 'org-token']);

        $this->assertCount(1, $host->accessibleRepositories());
        Http::assertSentCount(1);

        try {
            $host->repository('otro', 'r');
            $this->fail();
        } catch (SourceUnavailable $e) {
            $this->assertSame('owner_token_missing', $e->reason->key);
            $this->assertSame(['owner' => 'otro'], $e->reason->params);
        }
    }
}
