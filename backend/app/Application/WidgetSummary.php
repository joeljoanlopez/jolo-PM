<?php

declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\CardStatus;
use App\Domain\Model\Project;
use App\Domain\Port\BoardStore;
use App\Domain\Port\ProjectRepository;

/**
 * Resumen de todos los proyectos para widgets externos (Glance): lo justo para
 * pintar una barra de progreso por proyecto. Solo lee lo ya sincronizado;
 * nunca llama a GitHub. No incluye rutas, ramas ni tareas.
 */
final class WidgetSummary
{
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly BoardStore $boards,
    ) {
    }

    /** @return array{projects: list<array<string, mixed>>} */
    public function execute(): array
    {
        return ['projects' => array_map($this->project(...), $this->projects->all())];
    }

    /** @return array<string, mixed> */
    private function project(Project $project): array
    {
        $stored = $this->boards->load((int) $project->id);
        $summary = $stored['board']['summary'] ?? null;
        $total = (int) ($summary['total'] ?? 0);
        $done = (int) ($summary['done'] ?? 0);
        $columns = [];
        foreach (CardStatus::cases() as $status) {
            $columns[$status->value] = (int) ($summary['columns'][$status->value] ?? 0);
        }

        return [
            'id' => $project->id,
            'name' => $project->label(),
            'repository' => $project->fullName(),
            'total' => $total,
            'done' => $done,
            // Hacia abajo: el 100 % solo cuando está todo hecho.
            'percent' => $total > 0 ? intdiv($done * 100, $total) : 0,
            'columns' => $columns,
            'syncedAt' => $stored['board']['generatedAt'] ?? null,
            'error' => $stored['error'] ?? null,
        ];
    }
}
