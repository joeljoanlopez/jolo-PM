<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Port\ContentCache;
use App\Domain\Port\SourceHost;
use App\Infrastructure\Cache\CachingSourceHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FailingSourceHost;
use Tests\Support\FakeSourceHost;
use Tests\TestCase;

final class WidgetApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'widget-token-de-prueba-0123456789abcdef';

    private FakeSourceHost $github;

    protected function setUp(): void
    {
        parent::setUp();
        config(['jolopm.widget.token' => self::TOKEN]);
        $this->github = new FakeSourceHost();
        $this->github->files = [
            'docs/plan/E01.md' => "# E01\n- [x] a\n- [x] b\n- [ ] c",
            'docs/plan/E02.md' => "# E02\n- [x] d",
        ];
        $cache = $this->app->make(ContentCache::class);
        $this->app->instance(SourceHost::class, new CachingSourceHost($this->github, $cache));
    }

    public function test_summary_lists_every_project_with_its_progress(): void
    {
        $this->addPlanAndSignOut();

        $this->widget()
            ->assertOk()
            ->assertJsonCount(1, 'projects')
            ->assertJsonPath('projects.0.name', 'Mi plan')
            ->assertJsonPath('projects.0.repository', 'o/r')
            ->assertJsonPath('projects.0.total', 4)
            ->assertJsonPath('projects.0.done', 3)
            ->assertJsonPath('projects.0.percent', 75)
            ->assertJsonPath('projects.0.columns', ['todo' => 0, 'in_progress' => 1, 'review' => 0, 'done' => 1])
            ->assertJsonPath('projects.0.syncedAt', fn ($at) => is_string($at) && $at !== '')
            ->assertJsonPath('projects.0.error', null)
            // Solo el resumen: ni rutas ni tareas.
            ->assertJsonMissingPath('projects.0.paths')
            ->assertJsonMissingPath('projects.0.cards');
    }

    public function test_project_never_synced_shows_zero(): void
    {
        $this->signIn();
        $id = $this->postJson('/api/projects', ['repository' => 'o/r', 'paths' => ['docs/plan/*.md']])
            ->json('project.id');
        DB::table('board_snapshots')->where('project_id', $id)->delete();
        $this->cookieJar = [];

        $this->widget()
            ->assertOk()
            ->assertJsonPath('projects.0.percent', 0)
            ->assertJsonPath('projects.0.syncedAt', null)
            ->assertJsonPath('projects.0.columns.todo', 0);
    }

    public function test_sync_error_is_translated(): void
    {
        $this->signIn();
        $id = $this->postJson('/api/projects', ['repository' => 'o/r', 'paths' => ['docs/plan/*.md']])
            ->json('project.id');
        $this->app->instance(SourceHost::class, new class ($this->github) extends FailingSourceHost {
        });
        $this->postJson("/api/projects/$id/sync");
        $this->cookieJar = [];

        $this->widget(['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonPath('projects.0.percent', 75)
            ->assertJsonPath('projects.0.error', 'Cannot connect to GitHub: timeout');
    }

    public function test_without_token_or_with_a_wrong_one_it_answers_401_and_reveals_nothing(): void
    {
        $this->addPlanAndSignOut();

        foreach ([[], ['Authorization' => 'Bearer otro'], ['Authorization' => self::TOKEN]] as $headers) {
            $response = $this->getJson('/api/widgets/summary', $headers)
                ->assertUnauthorized()
                ->assertJsonPath('error.code', 'unauthenticated');
            $this->assertStringNotContainsString('Mi plan', (string) $response->getContent());
        }
    }

    public function test_a_session_does_not_replace_the_token(): void
    {
        $this->signIn();

        $this->getJson('/api/widgets/summary')->assertUnauthorized();
    }

    public function test_the_token_gives_no_access_to_the_rest_of_the_api(): void
    {
        $this->createAccount();
        $headers = ['Authorization' => 'Bearer ' . self::TOKEN];

        $this->getJson('/api/projects', $headers)->assertUnauthorized();
        $this->getJson('/api/repositories', $headers)->assertUnauthorized();
        $this->getJson('/api/projects/1/board', $headers)->assertUnauthorized();
        $this->postJson('/api/projects/1/sync', [], $headers)->assertUnauthorized();
    }

    public function test_without_widget_token_configured_the_route_does_not_exist(): void
    {
        config(['jolopm.widget.token' => '']);

        $this->widget()->assertNotFound();
        $this->getJson('/api/widgets/summary', ['Authorization' => 'Bearer '])->assertNotFound();
    }

    public function test_no_session_or_cookies_are_created(): void
    {
        // Como en producción: sesiones en la base de datos.
        config(['session.driver' => 'database']);
        $this->widget()->assertOk()->assertHeaderMissing('Set-Cookie');

        $this->assertSame(0, DB::table('sessions')->count());
    }

    /** @param array<string, string> $headers */
    private function widget(array $headers = []): TestResponse
    {
        return $this->getJson('/api/widgets/summary', ['Authorization' => 'Bearer ' . self::TOKEN, ...$headers]);
    }

    private function addPlanAndSignOut(): void
    {
        $this->signIn();
        $this->postJson('/api/projects', ['repository' => 'o/r', 'paths' => ['docs/plan/*.md'], 'name' => 'Mi plan'])
            ->assertCreated();
        // Peticiones siguientes como Glance: sin las cookies de la web.
        $this->cookieJar = [];
    }
}
