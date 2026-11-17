<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Aviso del alojamiento de código (un push, una PR que cambia…) de que el
 * tablero de alguna rama de un repo puede haber cambiado.
 */
final class SourceEvent
{
    /**
     * @param list<string> $branches ramas cuyo tablero puede haber cambiado
     */
    public function __construct(
        public readonly string $owner,
        public readonly string $name,
        public readonly string $defaultBranch,
        public readonly array $branches,
    ) {
    }

    /** Si el proyecto sigue este repo y una de las ramas afectadas. */
    public function affects(Project $project): bool
    {
        return strcasecmp($project->fullName(), "{$this->owner}/{$this->name}") === 0
            && in_array($project->branch ?? $this->defaultBranch, $this->branches, true);
    }
}
