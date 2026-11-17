<?php

declare(strict_types=1);

namespace App\Infrastructure\Console;

use App\Application\ProcessSyncQueue;
use App\Infrastructure\I18n\Translator;
use Illuminate\Console\Command;

/** Sincroniza lo que ha encolado el webhook. El scheduler lo lanza cada 5 s. */
final class SyncPendingProjectsCommand extends Command
{
    protected $signature = 'projects:sync-pending';

    protected $description = 'Sincroniza los proyectos que ha pedido el webhook de GitHub';

    public function handle(ProcessSyncQueue $process): int
    {
        $failed = 0;
        foreach ($process->execute() as $repository => $error) {
            if ($error === null) {
                $this->line("✓ $repository");
            } else {
                $failed++;
                $this->error("✗ $repository: " . Translator::translate($error));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
