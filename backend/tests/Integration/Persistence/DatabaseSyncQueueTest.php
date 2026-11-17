<?php

declare(strict_types=1);

namespace Tests\Integration\Persistence;

use App\Application\AddProject;
use App\Application\RemoveProject;
use App\Domain\Port\SyncQueue;
use Illuminate\Support\Facades\DB;
use Tests\Integration\IntegrationTestCase;
use Tests\Support\FakeGitHub;

final class DatabaseSyncQueueTest extends IntegrationTestCase
{
    use FakeGitHub;

    private SyncQueue $queue;

    private int $projectId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeGitHub();
        $this->queue = $this->app->make(SyncQueue::class);
        $this->projectId = (int) $this->app->make(AddProject::class)
            ->execute('o/r', null, ['docs/plan/*.md'], null)
            ->id;
    }

    public function test_requesting_the_same_project_twice_keeps_one_entry_with_the_latest_time(): void
    {
        $this->queue->request($this->projectId, new \DateTimeImmutable('2026-11-17 10:00:00.000001'));
        $this->queue->request($this->projectId, new \DateTimeImmutable('2026-11-17 10:00:03.500000'));

        $pending = $this->queue->pending();

        $this->assertSame([$this->projectId], array_keys($pending));
        $this->assertSame('10:00:03.500000', $pending[$this->projectId]->format('H:i:s.u'));
    }

    public function test_done_removes_the_entry(): void
    {
        $at = new \DateTimeImmutable('2026-11-17 10:00:00');
        $this->queue->request($this->projectId, $at);

        $this->queue->done($this->projectId, $this->queue->pending()[$this->projectId]);

        $this->assertSame([], $this->queue->pending());
    }

    public function test_a_request_that_arrives_during_the_sync_is_kept_for_the_next_round(): void
    {
        $this->queue->request($this->projectId, new \DateTimeImmutable('2026-11-17 10:00:00'));
        $seen = $this->queue->pending()[$this->projectId];

        // Llega otro push mientras se sincroniza.
        $this->queue->request($this->projectId, new \DateTimeImmutable('2026-11-17 10:00:02'));
        $this->queue->done($this->projectId, $seen);

        $this->assertSame([$this->projectId], array_keys($this->queue->pending()));
    }

    public function test_an_unreadable_time_is_dropped_instead_of_syncing_forever(): void
    {
        DB::table('pending_syncs')->insert(['project_id' => $this->projectId, 'requested_at' => 'basura']);

        $this->assertSame([], $this->queue->pending());
        $this->assertSame(0, DB::table('pending_syncs')->count());
    }

    public function test_removing_the_project_removes_its_pending_sync(): void
    {
        $this->queue->request($this->projectId, new \DateTimeImmutable());

        $this->app->make(RemoveProject::class)->execute($this->projectId);

        $this->assertSame([], $this->queue->pending());
    }
}
