<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Exception\DomainException;
use App\Domain\Exception\ProjectNotFound;
use App\Domain\Model\Message;
use App\Domain\Port\ProjectRepository;
use App\Domain\Port\SyncQueue;

/** Sincroniza los proyectos que el webhook ha dejado en la cola. */
final class ProcessSyncQueue
{
    public function __construct(
        private readonly SyncQueue $queue,
        private readonly ProjectRepository $projects,
        private readonly SyncProject $sync,
    ) {
    }

    /**
     * Un fallo esperado (GitHub caído, repo sin acceso…) también saca el
     * proyecto de la cola: el error queda guardado en su tablero y la
     * sincronización periódica lo volverá a intentar, sin martillear a GitHub
     * cada pocos segundos.
     *
     * @return array<string, ?Message> repositorio => null si fue bien, o el error
     */
    public function execute(): array
    {
        $results = [];
        foreach ($this->queue->pending() as $projectId => $requestedAt) {
            try {
                $repository = $this->projects->get($projectId)->fullName();
            } catch (ProjectNotFound) {
                // Borrado mientras esperaba: no hay nada que sincronizar.
                $this->queue->done($projectId, $requestedAt);
                continue;
            }

            try {
                $this->sync->execute($projectId);
                $results[$repository] = null;
            } catch (DomainException $e) {
                $results[$repository] = $e->reason;
            } finally {
                $this->queue->done($projectId, $requestedAt);
            }
        }

        return $results;
    }
}
