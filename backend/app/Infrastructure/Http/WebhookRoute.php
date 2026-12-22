<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use Illuminate\Routing\RouteCollectionInterface;

/**
 * La ruta del webhook sale de GITHUB_WEBHOOK_PATH. Va siempre bajo /api, que
 * es lo único que el nginx del frontend pasa al backend, así que
 * `/api/webhooks/github` y `webhooks/github` son la misma.
 *
 * En Laravel, dos rutas POST con la misma URI se pisan sin avisar: si la del
 * webhook coincidiera con la del login, nadie podría entrar. Por eso una ruta
 * que choca con otra, o con parámetros (`{id}`), impide arrancar.
 */
final class WebhookRoute
{
    /** @return string la URI sin `/api/` delante, lista para routes/api.php */
    public static function path(string $configured, RouteCollectionInterface $existing): string
    {
        $path = (string) preg_replace('#^(api/+)?#', '', trim($configured, '/ '));
        $path = $path === '' ? 'webhooks/github' : $path;

        if (str_contains($path, '{') || str_contains($path, '}')) {
            throw new \RuntimeException("GITHUB_WEBHOOK_PATH no puede llevar parámetros: /api/$path");
        }
        foreach ($existing->getRoutesByMethod()['POST'] ?? [] as $route) {
            if (self::sameShape($route->uri(), "api/$path")) {
                throw new \RuntimeException(
                    "GITHUB_WEBHOOK_PATH (/api/$path) choca con la ruta POST /{$route->uri()}: elige otra.",
                );
            }
        }

        return $path;
    }

    /** `api/projects/{id}/sync` casa con `api/projects/7/sync`. */
    private static function sameShape(string $routeUri, string $uri): bool
    {
        $pattern = preg_replace('#\\\\\{[^/]+\\\\\}#', '[^/]+', preg_quote($routeUri, '#'));

        return preg_match("#^$pattern$#", $uri) === 1;
    }
}
