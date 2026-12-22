<?php

use App\Infrastructure\GitHub\OwnerTokens;

return [

    'github' => [
        // Token de solo lectura (Contents + Pull requests + Metadata). Ver README.
        'token' => env('GITHUB_TOKEN', ''),
        // Tokens de otros propietarios (E09.5). Si el formato no es válido, la app
        // no arranca.
        'owner_tokens' => OwnerTokens::parse((string) env('GITHUB_TOKENS', '')),
        'api_url' => env('GITHUB_API_URL', 'https://api.github.com'),
        // Webhook (E09.1). Sin secreto, la ruta no existe (404).
        'webhook_secret' => env('GITHUB_WEBHOOK_SECRET', ''),
        // Ruta del webhook. Va siempre bajo /api, que es lo único que el nginx
        // del frontend pasa al backend: `/api/webhooks/github` y
        // `webhooks/github` son la misma.
        'webhook_path' => env('GITHUB_WEBHOOK_PATH', '/api/webhooks/github'),
    ],

    'sync' => [
        // Cada cuánto sincroniza el worker todos los proyectos (expresión cron).
        'cron' => env('SYNC_CRON', '*/5 * * * *'),
    ],

    'branches' => [
        // Ramas sin PR que se miran: las que tienen commits en estos días
        // (0 = no mirar ramas)...
        'lookback_days' => (int) env('BRANCH_LOOKBACK_DAYS', 14),
        // ...y como mucho tantas por proyecto, las más recientes. Cada una
        // cuesta una petición a GitHub por sincronización.
        'limit' => (int) env('BRANCH_LIMIT', 10),
    ],

    'auth' => [
        // Intentos fallidos por IP (login, segundo factor, código de
        // configuración) antes de responder 429, y ventana en segundos.
        'max_attempts' => (int) env('AUTH_MAX_ATTEMPTS', 5),
        'decay_seconds' => (int) env('AUTH_DECAY_SECONDS', 60),
        // Días que se guarda el registro de inicios de sesión.
        'login_log_days' => (int) env('LOGIN_LOG_DAYS', 90),
    ],

    'widget' => [
        // Token de solo lectura para GET /api/widgets/summary (widget de
        // Glance). Vacío: la ruta no existe. Ver README.
        'token' => env('WIDGET_TOKEN', ''),
    ],

    'cache' => [
        // Días sin usarse tras los que se purga el contenido de un fichero.
        'blob_ttl_days' => (int) env('BLOB_TTL_DAYS', 30),
    ],

];
