<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Controllers;

use App\Application\HandleSourceEvent;
use App\Infrastructure\GitHub\GitHubWebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Webhook de GitHub (E09.1). Es la única ruta pensada para llegar desde
 * internet, así que no usa sesión: la autentica la firma HMAC del cuerpo
 * (`X-Hub-Signature-256`) con GITHUB_WEBHOOK_SECRET.
 *
 * Solo encola y responde 202 enseguida: GitHub corta a los 10 s.
 */
final class GitHubWebhookController
{
    public function __invoke(Request $request, HandleSourceEvent $handle): JsonResponse
    {
        $secret = (string) config('jolopm.github.webhook_secret');
        if ($secret === '') {
            // Sin secreto no hay webhook: la ruta no existe.
            abort(404);
        }

        $body = $request->getContent();
        $expected = 'sha256=' . hash_hmac('sha256', $body, $secret);
        if (!hash_equals($expected, (string) $request->header('X-Hub-Signature-256', ''))) {
            return response()->json(['error' => [
                'code' => 'invalid_signature',
                'message' => __('errors.webhook_invalid_signature'),
            ]], 401);
        }

        $event = GitHubWebhookEvent::toSourceEvent(
            (string) $request->header('X-GitHub-Event', ''),
            self::payload($request, $body),
        );

        return response()->json(['queued' => $event === null ? 0 : count($handle->execute($event))], 202);
    }

    /**
     * GitHub manda JSON o, si así se configuró el webhook, un formulario con
     * el JSON en el campo `payload`.
     *
     * @return array<mixed>
     */
    private static function payload(Request $request, string $body): array
    {
        $json = $body;
        if (str_contains((string) $request->header('Content-Type'), 'application/x-www-form-urlencoded')) {
            // Del cuerpo crudo, que es lo que se ha firmado.
            parse_str($body, $form);
            $json = is_string($form['payload'] ?? null) ? $form['payload'] : '';
        }
        $payload = json_decode($json, true);

        return is_array($payload) ? $payload : [];
    }
}
