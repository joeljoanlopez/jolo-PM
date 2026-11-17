<?php

declare(strict_types=1);

namespace Tests\Integration\Http;

use App\Application\AddProject;
use App\Domain\Port\BoardStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Integration\IntegrationTestCase;
use Tests\Support\FakeGitHub;

/**
 * E09.1: GitHub avisa por webhook y el worker sincroniza en segundos. La
 * petición solo encola; `projects:sync-pending` (cada 5 s) sincroniza.
 */
final class GitHubWebhookTest extends IntegrationTestCase
{
    use FakeGitHub;

    private const SECRET = 'webhook-secret';

    private int $projectId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jolopm.github.webhook_secret' => self::SECRET]);
        $this->fakeGitHub();
        $this->projectId = (int) $this->app->make(AddProject::class)
            ->execute('o/r', null, ['docs/plan/*.md'], null)
            ->id;
        $this->github->treeRequests = 0;
    }

    public function test_without_a_configured_secret_the_route_does_not_exist(): void
    {
        config(['jolopm.github.webhook_secret' => '']);

        $this->deliver('push', $this->push('main'))
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found');
        $this->assertSame([], $this->queued());
    }

    public function test_a_missing_or_wrong_signature_answers_401_and_queues_nothing(): void
    {
        $body = (string) json_encode($this->push('main'));

        $this->call('POST', '/api/webhooks/github', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => 'push',
        ], $body)->assertUnauthorized()->assertJsonPath('error.code', 'invalid_signature');

        $this->deliver('push', $this->push('main'), 'otro-secreto')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'invalid_signature');

        $this->assertSame([], $this->queued());
    }

    public function test_ping_is_accepted_and_queues_nothing(): void
    {
        $this->deliver('ping', ['zen' => 'Keep it logically awesome.', 'repository' => $this->repository()])
            ->assertStatus(202)
            ->assertJsonPath('queued', 0);
        $this->assertSame([], $this->queued());
    }

    public function test_a_push_to_the_tracked_branch_queues_the_project_without_syncing_in_the_request(): void
    {
        $this->deliver('push', $this->push('main'))
            ->assertStatus(202)
            ->assertJsonPath('queued', 1);

        $this->assertSame([$this->projectId], $this->queued());
        $this->assertSame(0, $this->github->treeRequests);
    }

    public function test_the_repository_name_is_matched_ignoring_case(): void
    {
        $payload = $this->push('main');
        $payload['repository']['full_name'] = 'O/R';

        $this->deliver('push', $payload)->assertStatus(202)->assertJsonPath('queued', 1);
    }

    public function test_pushes_to_untracked_branches_tags_or_other_repos_are_ignored(): void
    {
        $tag = $this->push('main');
        $tag['ref'] = 'refs/tags/v1.0';
        $otherRepo = $this->push('main');
        $otherRepo['repository']['full_name'] = 'otro/repo';

        $this->deliver('push', $this->push('feature/x'))->assertStatus(202)->assertJsonPath('queued', 0);
        $this->deliver('push', $tag)->assertStatus(202)->assertJsonPath('queued', 0);
        $this->deliver('push', $otherRepo)->assertStatus(202)->assertJsonPath('queued', 0);

        $this->assertSame([], $this->queued());
    }

    public function test_a_project_with_its_own_branch_follows_that_branch(): void
    {
        DB::table('projects')->where('id', $this->projectId)->update(['branch' => 'develop']);

        $this->deliver('push', $this->push('main'))->assertJsonPath('queued', 0);
        $this->deliver('push', $this->push('develop'))->assertJsonPath('queued', 1);
    }

    public function test_pull_request_actions_that_change_the_board_queue_the_project(): void
    {
        foreach (['opened', 'reopened', 'synchronize', 'closed', 'edited'] as $action) {
            $this->deliver('pull_request', $this->pullRequest($action, 'main'))
                ->assertStatus(202)
                ->assertJsonPath('queued', 1, $action);
        }
    }

    public function test_pull_request_actions_that_do_not_change_the_board_are_ignored(): void
    {
        foreach (['labeled', 'assigned', 'review_requested'] as $action) {
            $this->deliver('pull_request', $this->pullRequest($action, 'main'))
                ->assertStatus(202)
                ->assertJsonPath('queued', 0, $action);
        }
        $this->deliver('pull_request', $this->pullRequest('opened', 'feature/x'))->assertJsonPath('queued', 0);

        $this->assertSame([], $this->queued());
    }

    public function test_retargeting_a_pull_request_away_from_the_tracked_branch_queues_the_project(): void
    {
        $payload = $this->pullRequest('edited', 'feature/x');
        $payload['changes'] = ['base' => ['ref' => ['from' => 'main']]];

        $this->deliver('pull_request', $payload)->assertJsonPath('queued', 1);
    }

    public function test_other_events_are_accepted_and_ignored(): void
    {
        $this->deliver('issues', ['action' => 'opened', 'repository' => $this->repository()])
            ->assertStatus(202)
            ->assertJsonPath('queued', 0);
    }

    public function test_form_encoded_deliveries_are_supported(): void
    {
        $body = http_build_query(['payload' => json_encode($this->push('main'))]);

        $this->call('POST', '/api/webhooks/github', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_GITHUB_EVENT' => 'push',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, self::SECRET),
        ], $body)->assertStatus(202)->assertJsonPath('queued', 1);
    }

    public function test_ten_pushes_in_a_row_produce_a_single_sync(): void
    {
        $this->github->files['docs/plan/E02.md'] = "# E02\n- [x] c";

        for ($i = 0; $i < 10; $i++) {
            $this->deliver('push', $this->push('main'))->assertStatus(202);
        }
        $this->assertSame([$this->projectId], $this->queued());

        $this->artisan('projects:sync-pending')->expectsOutput('✓ o/r')->assertSuccessful();

        $this->assertSame(1, $this->github->treeRequests);
        $this->assertSame([], $this->queued());
        $board = $this->app->make(BoardStore::class)->load($this->projectId)['board'] ?? [];
        $this->assertSame(2, $board['summary']['done'] ?? null);
    }

    public function test_with_nothing_queued_the_worker_does_not_touch_github(): void
    {
        $this->artisan('projects:sync-pending')->assertSuccessful();

        $this->assertSame(0, $this->github->treeRequests);
    }

    public function test_a_failing_sync_is_not_retried_every_few_seconds(): void
    {
        $this->deliver('push', $this->push('main'));
        $this->breakGitHub();

        $this->artisan('projects:sync-pending')
            ->expectsOutput('✗ o/r: No se puede conectar con GitHub: timeout')
            ->assertFailed();

        $this->assertSame([], $this->queued());
    }

    public function test_the_webhook_needs_no_session_or_csrf_token(): void
    {
        $this->deliver('push', $this->push('main'))->assertStatus(202)->assertCookieMissing('XSRF-TOKEN');
    }

    /** @param array<string, mixed> $payload */
    private function deliver(string $event, array $payload, string $secret = self::SECRET): TestResponse
    {
        $body = (string) json_encode($payload);

        return $this->call('POST', '/api/webhooks/github', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => $event,
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, $secret),
            // Symfony manda `en-us` si no se dice nada, y el idioma de la
            // petición se queda para el comando que se lanza después.
            'HTTP_ACCEPT_LANGUAGE' => 'es',
        ], $body);
    }

    /** @return array<string, mixed> */
    private function push(string $branch): array
    {
        return ['ref' => "refs/heads/$branch", 'deleted' => false, 'repository' => $this->repository()];
    }

    /** @return array<string, mixed> */
    private function pullRequest(string $action, string $base): array
    {
        return [
            'action' => $action,
            'number' => 7,
            'pull_request' => ['number' => 7, 'base' => ['ref' => $base]],
            'repository' => $this->repository(),
        ];
    }

    /** @return array<string, string> */
    private function repository(): array
    {
        return ['full_name' => 'o/r', 'default_branch' => 'main'];
    }

    /** @return list<int> */
    private function queued(): array
    {
        return DB::table('pending_syncs')->pluck('project_id')->map(fn ($id) => (int) $id)->all();
    }
}
