<?php

declare(strict_types=1);

namespace App\Domain\Port;

/**
 * Sincronizaciones pendientes, una como mucho por proyecto: pedirla otra vez
 * antes de que se haga solo actualiza la hora. Así varios avisos seguidos del
 * mismo repo acaban en una única sincronización.
 */
interface SyncQueue
{
    public function request(int $projectId, \DateTimeImmutable $at): void;

    /** @return array<int, \DateTimeImmutable> proyecto => hora de la última petición */
    public function pending(): array;

    /**
     * Quita la petición, salvo que haya llegado otra después de `$requestedAt`
     * (mientras se sincronizaba): esa se queda para la siguiente vuelta.
     */
    public function done(int $projectId, \DateTimeImmutable $requestedAt): void;
}
