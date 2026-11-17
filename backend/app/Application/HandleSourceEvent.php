<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\SourceEvent;
use App\Domain\Port\Clock;
use App\Domain\Port\ProjectRepository;
use App\Domain\Port\SyncQueue;

/**
 * Del aviso de un repo y sus ramas a los proyectos afectados, cuya
 * sincronización se encola para el worker. No sincroniza aquí: el webhook
 * tiene que responder enseguida.
 */
final class HandleSourceEvent
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly SyncQueue $queue,
        private readonly Clock $clock,
    ) {
    }

    /** @return list<int> los proyectos encolados */
    public function execute(SourceEvent $event): array
    {
        $queued = [];
        foreach ($this->projects->all() as $project) {
            if ($project->id !== null && $event->affects($project)) {
                $this->queue->request($project->id, $this->clock->now());
                $queued[] = $project->id;
            }
        }

        return $queued;
    }
}
