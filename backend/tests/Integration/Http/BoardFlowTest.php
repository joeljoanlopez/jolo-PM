<?php

declare(strict_types=1);

namespace Tests\Integration\Http;

use Illuminate\Testing\TestResponse;
use Tests\Integration\IntegrationTestCase;
use Tests\Support\FakeGitHub;

/**
 * Aceptación de extremo a extremo: solo la API HTTP, con GitHub falso y todo
 * lo demás de verdad (SQLite en fichero, caché, casos de uso, traducciones).
 *
 * Cada flujo inicia sesión primero, como la web tras el login (E10).
 */
final class BoardFlowTest extends IntegrationTestCase
{
    use FakeGitHub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeGitHub();
        // Las peticiones de prueba de Symfony llevan `en-us` si no se dice nada.
        $this->withHeader('Accept-Language', 'es');
    }

    public function test_without_a_session_the_api_answers_401(): void
    {
        $this->getJson('/api/repositories')->assertUnauthorized();
        $this->getJson('/api/projects')->assertUnauthorized();
        $this->postJson('/api/projects', ['repository' => 'o/r', 'paths' => ['docs/plan/*.md']])
            ->assertUnauthorized();
    }

    public function test_adding_a_project_syncs_it_and_shows_its_cards_in_their_columns(): void
    {
        $this->signIn();
        $this->getJson('/api/repositories')->assertOk()->assertJsonPath('0.fullName', 'o/r');

        $id = $this->postJson('/api/projects', ['repository' => 'o/r', 'paths' => ['docs/plan/*.md']])
            ->assertCreated()
            ->json('project.id');

        $this->assertSame(
            ['docs/plan/E01.md' => 'in_progress', 'docs/plan/E02.md' => 'todo'],
            $this->columns($this->getJson("/api/projects/$id/board")->assertOk()),
        );
        $this->getJson('/api/projects')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.repository', 'o/r')
            ->assertJsonPath('0.summary.total', 3)
            ->assertJsonPath('0.summary.done', 1);
    }

    public function test_a_pull_request_moves_the_card_to_review_until_it_is_merged(): void
    {
        $this->signIn();
        $id = $this->addPlan();

        $this->github->openPullRequest(7, ['docs/plan/E02.md' => "# E02\n- [x] c"]);
        $board = $this->postJson("/api/projects/$id/sync")
            ->assertOk()
            ->assertJsonPath('board.cards.1.pullRequests.0.number', 7);
        $this->assertSame('review', $this->columns($board)['docs/plan/E02.md']);

        // Merge: la PR se cierra y el cambio llega a la rama principal.
        $this->github->pullRequests = [];
        $this->github->files['docs/plan/E02.md'] = "# E02\n- [x] c";
        $board = $this->postJson("/api/projects/$id/sync")->assertOk();
        $this->assertSame('done', $this->columns($board)['docs/plan/E02.md']);
    }

    public function test_editing_a_project_recalculates_its_board_and_deleting_it_removes_everything(): void
    {
        $this->signIn();
        $this->github->files['docs/plan/PLAN.md'] = "# Plan\n## A\n- [x] a\n## B\n- [ ] b";
        $id = $this->addPlan();

        $board = $this->patchJson("/api/projects/$id", [
            'paths' => ['docs/plan/PLAN.md'],
            'groupBy' => 'section',
            'name' => 'Plan único',
        ])->assertOk()->assertJsonPath('project.label', 'Plan único');
        $this->assertSame(
            ['docs/plan/PLAN.md#a' => 'done', 'docs/plan/PLAN.md#b' => 'todo'],
            $this->columns($board),
        );

        $this->deleteJson("/api/projects/$id")->assertNoContent();

        $this->getJson('/api/projects')->assertOk()->assertExactJson([]);
        $this->getJson("/api/projects/$id/board")->assertNotFound();
        $this->assertDatabaseMissing('board_snapshots', ['project_id' => $id]);
    }

    public function test_when_github_fails_the_last_good_board_stays_until_it_recovers(): void
    {
        $this->signIn();
        $id = $this->addPlan();

        $this->breakGitHub();
        $this->postJson("/api/projects/$id/sync")
            ->assertStatus(502)
            ->assertJsonPath('error.code', 'source_unavailable');
        $this->getJson("/api/projects/$id/board")
            ->assertOk()
            ->assertJsonPath('board.summary.total', 3)
            ->assertJsonPath('error', 'No se puede conectar con GitHub: timeout');

        $this->fakeGitHub();
        $this->postJson("/api/projects/$id/sync")->assertOk()->assertJsonPath('error', null);
    }

    public function test_invalid_requests_get_a_stable_error_and_change_nothing(): void
    {
        $this->signIn();
        $id = $this->addPlan();

        $this->postJson('/api/projects', ['paths' => 'no es una lista'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['message', 'fields' => ['repository', 'paths']]]);
        $this->postJson('/api/projects', ['repository' => 'nadie/nada', 'paths' => ['*.md']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'repository_not_accessible');
        $this->postJson('/api/projects', ['repository' => 'o/r', 'paths' => ['*.md']])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'duplicate_project');
        $this->patchJson("/api/projects/$id", ['repository' => 'otro/repo', 'paths' => ['*.md']])
            ->assertStatus(422)
            ->assertJsonPath('error.fields.repository', fn ($m) => is_string($m) && $m !== '');

        foreach (
            [
                ['patch', '/api/projects/999', ['paths' => ['*.md']]],
                ['delete', '/api/projects/999', []],
                ['post', '/api/projects/999/sync', []],
                ['get', '/api/projects/999/board', []],
            ] as [$method, $uri, $data]
        ) {
            $this->json($method, $uri, $data)->assertNotFound()->assertJsonPath('error.code', 'not_found');
        }
        $this->getJson('/api/no-existe')->assertNotFound()->assertJsonPath('error.code', 'not_found');

        $this->getJson('/api/projects')
            ->assertJsonCount(1)
            ->assertJsonPath('0.paths', ['docs/plan/*.md']);
    }

    public function test_tasks_and_files_added_by_a_pull_request_show_as_new_without_counting(): void
    {
        $this->signIn();
        $id = $this->addPlan();

        $this->github->openPullRequest(9, [
            'docs/plan/E02.md' => "# E02\n- [ ] c\n- [ ] d\n- [x] e",
            'docs/plan/E03.md' => "# E03\n- [ ] f",
            'README.md' => '- [ ] fuera del glob',
        ]);
        $board = $this->postJson("/api/projects/$id/sync")
            ->assertOk()
            ->assertJsonPath('board.summary.total', 3)
            ->assertJsonPath('board.summary.done', 1);

        $this->assertSame(
            ['docs/plan/E01.md' => 'in_progress', 'docs/plan/E02.md' => 'todo', 'docs/plan/E03.md' => 'review'],
            $this->columns($board),
        );
        $e02 = $board->json('board.cards.1');
        $this->assertSame([1, 0, 0], [$e02['total'], $e02['done'], $e02['review']]);
        $this->assertSame(
            [['c', false, []], ['d', true, [9]], ['e', true, [9]]],
            array_map(fn ($t) => [$t['text'], $t['new'], $t['prs']], $e02['tasks']),
        );
        $this->assertSame([9], array_column($e02['pullRequests'], 'number'));
        $board->assertJsonPath('board.cards.2.new', true)->assertJsonPath('board.cards.2.total', 0);
    }

    public function test_a_recent_branch_shows_its_work_until_it_opens_a_pull_request(): void
    {
        $this->signIn();
        $this->github->pushBranch('feature/c', ['docs/plan/E02.md' => "# E02\n- [x] c"], daysAgo: 2);
        $this->github->pushBranch('vieja', ['docs/plan/E01.md' => "# E01\n## Subtareas\n- [x] a\n- [x] b"], 30);
        $id = $this->addPlan();

        $board = $this->getJson("/api/projects/$id/board")->assertOk();
        $this->assertSame(
            ['docs/plan/E01.md' => 'in_progress', 'docs/plan/E02.md' => 'in_progress'],
            $this->columns($board),
        );
        $board->assertJsonPath('board.cards.1.tasks.0.state', 'branch')
            ->assertJsonPath('board.cards.1.tasks.0.branches', ['feature/c'])
            ->assertJsonPath('board.cards.1.branches.0.name', 'feature/c')
            ->assertJsonPath('board.cards.1.done', 0)
            ->assertJsonPath('board.cards.0.tasks.1.state', 'pending');
        // La rama vieja no se consulta; la principal, tampoco.
        $this->assertSame(['feature/c'], $this->github->branchFileRequests);

        // Se abre la PR desde la rama: pasa a revisión y la rama deja de mirarse.
        $this->github->branchFileRequests = [];
        $this->github->openPullRequest(11, ['docs/plan/E02.md' => "# E02\n- [x] c"], headRef: 'feature/c');
        $board = $this->postJson("/api/projects/$id/sync")->assertOk();
        $this->assertSame('review', $this->columns($board)['docs/plan/E02.md']);
        $board->assertJsonPath('board.cards.1.tasks.0.state', 'review')
            ->assertJsonPath('board.cards.1.branches', []);
        $this->assertSame([], $this->github->branchFileRequests);
    }

    public function test_commit_dates_are_asked_once_per_sha_and_branches_can_be_turned_off(): void
    {
        $this->signIn();
        $this->github->pushBranch('wip', ['docs/plan/E02.md' => "# E02\n- [x] c"]);
        $id = $this->addPlan();
        $this->postJson("/api/projects/$id/sync")->assertOk();

        $this->assertSame(['head-wip'], $this->github->commitRequests);

        config(['jolopm.branches.lookback_days' => 0]);
        $this->app->forgetInstance(\App\Application\SyncProject::class);
        $board = $this->postJson("/api/projects/$id/sync")->assertOk();
        $this->assertSame('todo', $this->columns($board)['docs/plan/E02.md']);
    }

    private function addPlan(): int
    {
        return $this->postJson('/api/projects', ['repository' => 'o/r', 'paths' => ['docs/plan/*.md']])
            ->assertCreated()
            ->json('project.id');
    }

    /** @return array<string, string> clave de tarjeta => columna */
    private function columns(TestResponse $response): array
    {
        return array_column($response->json('board.cards'), 'status', 'key');
    }
}
