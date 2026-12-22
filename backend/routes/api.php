<?php

use App\Infrastructure\Http\Controllers\AuthController;
use App\Infrastructure\Http\Controllers\GitHubWebhookController;
use App\Infrastructure\Http\Controllers\ProjectController;
use App\Infrastructure\Http\Controllers\RepositoryController;
use App\Infrastructure\Http\Controllers\WidgetController;
use App\Infrastructure\Http\Middleware\RequireAuthentication;
use App\Infrastructure\Http\Middleware\RequireWidgetToken;
use App\Infrastructure\Http\Middleware\VerifyCsrfToken;
use App\Infrastructure\Http\WebhookRoute;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

// Todas cuelgan de /api (lo pone bootstrap/app.php).

// Públicas: la comprobación de salud y el propio login.
Route::get('/health', fn () => ['status' => 'ok']);

Route::prefix('auth')->controller(AuthController::class)->group(function () {
    Route::get('/me', 'me');

    Route::get('/setup', 'setupStatus');
    Route::post('/setup/code', 'setupCode');
    Route::post('/setup/password', 'setupPassword');
    Route::post('/setup/two-factor', 'setupTwoFactor');

    Route::post('/login', 'login');
    Route::post('/two-factor', 'twoFactor');
    Route::post('/logout', 'logout');

    Route::post('/recovery-codes', 'regenerateRecoveryCodes')->middleware(RequireAuthentication::class);
});

// Widgets externos (Glance): con WIDGET_TOKEN en vez de sesión. Sin cookies
// ni sesión: cada consulta del widget crearía una sesión nueva en la base de
// datos, y la cookie de sesión no debe valer aquí ni al revés.
Route::middleware(RequireWidgetToken::class)
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        VerifyCsrfToken::class,
    ])
    ->group(function () {
        Route::get('/widgets/summary', [WidgetController::class, 'summary']);
    });

// Todo lo demás exige sesión iniciada (contraseña y segundo factor).
Route::middleware(RequireAuthentication::class)->group(function () {
    Route::get('/repositories', [RepositoryController::class, 'index']);

    Route::get('/projects', [ProjectController::class, 'index']);
    Route::post('/projects', [ProjectController::class, 'store']);
    Route::patch('/projects/{id}', [ProjectController::class, 'update'])->whereNumber('id');
    Route::delete('/projects/{id}', [ProjectController::class, 'destroy'])->whereNumber('id');
    Route::post('/projects/{id}/sync', [ProjectController::class, 'sync'])->whereNumber('id');
    Route::get('/projects/{id}/board', [ProjectController::class, 'board'])->whereNumber('id');
});

// Webhook de GitHub (E09.1): lo autentica su firma HMAC, no la sesión, así que
// va sin cookies, sesión ni CSRF. La ruta se configura con GITHUB_WEBHOOK_PATH
// y va la última para comprobar que no pisa ninguna de las de arriba.
Route::post(
    WebhookRoute::path((string) config('jolopm.github.webhook_path'), Route::getRoutes()),
    GitHubWebhookController::class,
)->withoutMiddleware([
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    VerifyCsrfToken::class,
]);
