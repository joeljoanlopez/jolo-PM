<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Middleware;

use App\Domain\Exception\LoginRequired;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Rutas de widgets externos (Glance): piden `Authorization: Bearer
 * <WIDGET_TOKEN>` en vez de la sesión. Sin WIDGET_TOKEN configurado, la ruta
 * no existe (404). El token solo vale en las rutas que llevan este middleware.
 */
final class RequireWidgetToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('jolopm.widget.token');
        if ($expected === '') {
            throw new NotFoundHttpException();
        }

        // Comparación en tiempo constante: no da pistas de cuánto se acierta.
        if (!hash_equals($expected, (string) $request->bearerToken())) {
            throw LoginRequired::widgetToken();
        }

        return $next($request);
    }
}
