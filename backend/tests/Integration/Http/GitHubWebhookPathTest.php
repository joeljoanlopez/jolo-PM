<?php

declare(strict_types=1);

namespace Tests\Integration\Http;

use Illuminate\Support\Facades\Facade;
use Tests\Integration\IntegrationTestCase;

/** La ruta del webhook sale de GITHUB_WEBHOOK_PATH: cada instalación pone la suya. */
final class GitHubWebhookPathTest extends IntegrationTestCase
{
    private static string $path = '/api/hooks/mi-ruta/';

    public function createApplication()
    {
        // Las rutas se registran al arrancar, así que la variable va antes.
        $_ENV['GITHUB_WEBHOOK_PATH'] = $_SERVER['GITHUB_WEBHOOK_PATH'] = self::$path;

        return parent::createApplication();
    }

    protected function tearDown(): void
    {
        unset($_ENV['GITHUB_WEBHOOK_PATH'], $_SERVER['GITHUB_WEBHOOK_PATH']);
        self::$path = '/api/hooks/mi-ruta/';
        parent::tearDown();
    }

    public function test_the_webhook_answers_on_the_configured_path_only(): void
    {
        config(['jolopm.github.webhook_secret' => 's']);
        $body = '{"zen":"hi"}';
        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => 'ping',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 's'),
        ];

        $this->call('POST', '/api/hooks/mi-ruta', [], [], [], $headers, $body)->assertStatus(202);
        $this->call('POST', '/api/webhooks/github', [], [], [], $headers, $body)->assertNotFound();
    }

    /** Si pisara el login, nadie podría entrar: mejor no arrancar y decir por qué. */
    public function test_a_path_that_collides_with_another_route_stops_the_app_from_booting(): void
    {
        foreach (['/api/auth/login', 'auth/logout', '/api/projects', 'projects/{id}/sync', 'hooks/{x}'] as $path) {
            self::$path = $path;
            $error = null;
            try {
                $this->createApplication();
            } catch (\RuntimeException $e) {
                $error = $e->getMessage();
            } finally {
                // Arrancar otra app cambia los facades; los del test siguen con la suya.
                Facade::clearResolvedInstances();
                Facade::setFacadeApplication($this->app);
            }
            $this->assertStringContainsString('GITHUB_WEBHOOK_PATH', (string) $error, "$path debería rechazarse");
        }
    }
}
