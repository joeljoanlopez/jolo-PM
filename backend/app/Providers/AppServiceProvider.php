<?php

namespace App\Providers;

use App\Application\SyncProject;
use App\Domain\Port\AccountRepository;
use App\Domain\Port\BoardStore;
use App\Domain\Port\Clock;
use App\Domain\Port\ContentCache;
use App\Domain\Port\LoginAttemptLimiter;
use App\Domain\Port\LoginLog;
use App\Domain\Port\PasswordHasher;
use App\Domain\Port\ProjectRepository;
use App\Domain\Port\SecretCipher;
use App\Domain\Port\SourceHost;
use App\Domain\Port\SyncQueue;
use App\Infrastructure\Auth\LaravelLoginAttemptLimiter;
use App\Infrastructure\Auth\LaravelPasswordHasher;
use App\Infrastructure\Auth\LaravelSecretCipher;
use App\Infrastructure\Auth\SystemClock;
use App\Infrastructure\Cache\CachingSourceHost;
use App\Infrastructure\GitHub\GitHubSourceHost;
use App\Infrastructure\Persistence\DatabaseAccountRepository;
use App\Infrastructure\Persistence\DatabaseLoginLog;
use App\Infrastructure\Persistence\DatabaseSyncQueue;
use App\Infrastructure\Persistence\EloquentBoardStore;
use App\Infrastructure\Persistence\EloquentContentCache;
use App\Infrastructure\Persistence\EloquentProjectRepository;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\ServiceProvider;

/**
 * Raíz de composición: el único sitio que conecta cada puerto del dominio
 * (interfaz en App\Domain\Port) con su adaptador (App\Infrastructure).
 *
 * Para cambiar una pieza —GitLab en vez de GitHub, MySQL en vez de SQLite,
 * Redis para la caché— se escribe otro adaptador que implemente el mismo puerto
 * y se cambia su línea aquí. Domain y Application no se tocan.
 */
class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProjectRepository::class, EloquentProjectRepository::class);
        $this->app->singleton(BoardStore::class, EloquentBoardStore::class);
        $this->app->singleton(ContentCache::class, EloquentContentCache::class);
        $this->app->singleton(SyncQueue::class, DatabaseSyncQueue::class);

        $this->app->singleton(SourceHost::class, fn ($app) => new CachingSourceHost(
            new GitHubSourceHost(
                $app->make(Http::class),
                (string) config('jolopm.github.token'),
                (string) config('jolopm.github.api_url'),
                (array) config('jolopm.github.owner_tokens'),
            ),
            $app->make(ContentCache::class),
        ));

        $this->app->when(SyncProject::class)
            ->needs('$branchLookbackDays')
            ->giveConfig('jolopm.branches.lookback_days');
        $this->app->when(SyncProject::class)
            ->needs('$branchLimit')
            ->giveConfig('jolopm.branches.limit');

        // Login.
        $this->app->singleton(AccountRepository::class, DatabaseAccountRepository::class);
        $this->app->singleton(LoginLog::class, DatabaseLoginLog::class);
        $this->app->singleton(PasswordHasher::class, LaravelPasswordHasher::class);
        $this->app->singleton(SecretCipher::class, LaravelSecretCipher::class);
        $this->app->singleton(Clock::class, SystemClock::class);
        $this->app->singleton(LoginAttemptLimiter::class, fn ($app) => new LaravelLoginAttemptLimiter(
            $app->make(RateLimiter::class),
            (int) config('jolopm.auth.max_attempts'),
            (int) config('jolopm.auth.decay_seconds'),
        ));
    }
}
