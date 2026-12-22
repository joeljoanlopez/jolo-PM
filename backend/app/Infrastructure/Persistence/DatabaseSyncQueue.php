<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Port\SyncQueue;
use Illuminate\Database\ConnectionInterface;

/** Tabla `pending_syncs`: proyecto y hora de la última petición. */
final class DatabaseSyncQueue implements SyncQueue
{
    private const FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    public function request(int $projectId, \DateTimeImmutable $at): void
    {
        $this->db->table('pending_syncs')->upsert(
            [['project_id' => $projectId, 'requested_at' => $at->format(self::FORMAT)]],
            ['project_id'],
            ['requested_at'],
        );
    }

    public function pending(): array
    {
        $pending = [];
        foreach ($this->db->table('pending_syncs')->orderBy('requested_at')->get() as $row) {
            $at = \DateTimeImmutable::createFromFormat(self::FORMAT, (string) $row->requested_at);
            if ($at === false) {
                // Una hora ilegible nunca casaría en done() y se sincronizaría
                // cada 5 s para siempre: se descarta (queda el cron de respaldo).
                $this->db->table('pending_syncs')->where('project_id', $row->project_id)->delete();
                continue;
            }
            $pending[(int) $row->project_id] = $at;
        }

        return $pending;
    }

    public function done(int $projectId, \DateTimeImmutable $requestedAt): void
    {
        // Solo si nadie la ha vuelto a pedir: entonces la hora habría cambiado.
        $this->db->table('pending_syncs')
            ->where('project_id', $projectId)
            ->where('requested_at', $requestedAt->format(self::FORMAT))
            ->delete();
    }
}
