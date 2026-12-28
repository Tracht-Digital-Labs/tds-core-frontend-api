<?php
declare(strict_types=1);

namespace Tds\CoreFrontendApi\Tests;

use DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tds\CoreFrontendApi\Bootstrap;
use Tds\CoreFrontendApi\Mail\BrandedMailer;
use Tds\CoreFrontendApi\Mail\CoreMailTemplates;
use Tds\CoreFrontendApi\Mail\MailTemplateRoutes;
use Tds\CoreFrontendApi\Mail\MailTemplates;
use Tds\CoreFrontendApi\Tests\Support\MemorySettingsStore;
use Tds\CoreFrontendApi\Tests\Support\RecordingMailer;
use Tds\Frontend\Contract\Mailer;
use Tds\Frontend\Contract\UserContext;

final class MailTemplateRoutesTest extends TestCase
{
    private const RESET = '/admin/mail/templates/core:password-reset';

    private RecordingMailer $transport;

    private function app(bool $admin = true): App
    {
        $user = $this->createMock(UserContext::class);
        $user->method('isAuthenticated')->willReturn(true);
        $user->method('isAdmin')->willReturn($admin);
        $user->method('email')->willReturn('admin@example.de');

        $store = new MemorySettingsStore();
        $templates = new MailTemplates(CoreMailTemplates::all(), static fn () => $store);
        $this->transport = new RecordingMailer();
        $container = new Container();
        $container->set(UserContext::class, $user);
        $container->set(MailTemplates::class, $templates);
        $container->set(Mailer::class, new BrandedMailer($this->transport, $templates));
        $app = AppFactory::createFromContainer($container);
        MailTemplateRoutes::register($app, $container);
        return $app;
    }

    /**
     * @param array<string,mixed> $body
     * @return array{int,array<string,mixed>}
     */
    private static function call(App $app, string $method, string $path, array $body = []): array
    {
        $res = $app->handle((new ServerRequestFactory())->createServerRequest($method, $path)->withParsedBody($body));
        return [$res->getStatusCode(), (array) json_decode((string) $res->getBody(), true)];
    }

    /** @return array<string,array{string,string}> */
    public static function routes(): array
    {
        return [
            'list' => ['GET', '/admin/mail/templates'],
            'save' => ['PUT', self::RESET],
            'preview' => ['POST', self::RESET . '/preview'],
            'test' => ['POST', self::RESET . '/test'],
            'frame' => ['PUT', '/admin/mail/frame'],
        ];
    }

    #[DataProvider('routes')]
    public function testIsForAdminsOnly(string $method, string $path): void
    {
        self::assertSame(403, self::call($this->app(admin: false), $method, $path)[0]);
        $real = Bootstrap::createApp(dirname(__DIR__));
        self::assertSame(401, self::call($real, $method, $path)[0], 'mounted in the real app');
    }

    public function testSavingTheDefaultsAgainUndoesAChange(): void
    {
        $app = $this->app();
        $texts = [...CoreMailTemplates::passwordReset('de')->defaults(), 'subject' => 'Ihr neues Passwort'];
        [$status, $saved] = self::call($app, 'PUT', self::RESET, $texts);
        self::assertSame(200, $status);
        self::assertTrue($saved['changed']);

        [, $list] = self::call($app, 'GET', '/admin/mail/templates');
        $listed = array_column($list['templates'], null, 'id')['core:password-reset'];
        self::assertSame('Ihr neues Passwort', $listed['texts']['subject']);
        self::assertSame('Passwort zurücksetzen', $listed['defaults']['subject']);

        [, $reset] = self::call($app, 'PUT', self::RESET, $listed['defaults']);
        self::assertFalse($reset['changed']);
        self::assertSame('Passwort zurücksetzen', $reset['texts']['subject']);
    }

    public function testRefusalsNameTheReason(): void
    {
        $app = $this->app();
        [$status, $body] = self::call($app, 'PUT', self::RESET, ['subject' => 'x', 'body' => '{{foo}}', 'button' => 'y']);
        self::assertSame(422, $status);
        self::assertStringContainsString('{{foo}}', $body['error']);
        self::assertSame(404, self::call($app, 'PUT', '/admin/mail/templates/core:gibt-es-nicht')[0]);
    }

    public function testPreviewAndTestUseTheDraftAndSaveNothing(): void
    {
        $app = $this->app();
        $draft = [...CoreMailTemplates::passwordReset('de')->defaults(), 'heading' => 'Entwurf'];
        [$status, $preview] = self::call($app, 'POST', self::RESET . '/preview', $draft);
        self::assertSame(200, $status);
        self::assertStringContainsString('Entwurf', $preview['html']);
        self::assertStringContainsString('src="data:image/png;base64,', $preview['html']);

        [$status, $sent] = self::call($app, 'POST', self::RESET . '/test', $draft);
        self::assertSame([200, 'admin@example.de'], [$status, $sent['to']]);
        self::assertSame('admin@example.de', $this->transport->sent[0]->toEmail);
        self::assertStringContainsString('Entwurf', $this->transport->sent[0]->htmlBody);
        self::assertStringStartsWith('[Test] ', $this->transport->sent[0]->subject);

        [, $list] = self::call($app, 'GET', '/admin/mail/templates');
        self::assertNotContains(true, array_column($list['templates'], 'changed'));
    }
}
