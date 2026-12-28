<?php
declare(strict_types=1);

namespace Tds\CoreFrontendApi\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tds\CoreFrontendApi\Bootstrap;
use Tds\CoreFrontendApi\Mail\BrandedMailer;
use Tds\CoreFrontendApi\Mail\MailFrame;
use Tds\CoreFrontendApi\Mail\MailTemplates;
use Tds\CoreFrontendApi\Service\SmtpMailer;
use Tds\CoreFrontendApi\Tests\Support\MemorySettingsStore;
use Tds\CoreFrontendApi\Tests\Support\RecordingMailer;
use Tds\Frontend\Contract\Email;
use Tds\Frontend\Contract\MailPlaceholder;
use Tds\Frontend\Contract\MailTemplate;
use Tds\Frontend\Contract\MailTemplateRenderer;

/** Which text goes out, what may be saved, and what every mail looks like. */
final class MailTemplatesTest extends TestCase
{
    private MemorySettingsStore $store;
    private MailTemplate $template;
    private MailTemplates $templates;
    private RecordingMailer $transport;

    protected function setUp(): void
    {
        $this->store = new MemorySettingsStore();
        $this->template = new MailTemplate(
            'demo:mail',
            'Demo',
            '',
            'Ticket {{ticket}}: {{name}}',
            'Hallo {{name}}',
            [new MailPlaceholder('ticket', 'Nummer', '#1', 'subject'), new MailPlaceholder('name', 'Name', 'Erika')],
            'Überschrift',
            'Öffnen',
            'link',
        );
        $this->templates = new MailTemplates(['demo:mail' => $this->template], fn () => $this->store);
        $this->transport = new RecordingMailer();
    }

    private function send(Email $email): Email
    {
        (new BrandedMailer($this->transport, $this->templates))->send($email);
        return $this->transport->sent[array_key_last($this->transport->sent)];
    }

    private function mail(): Email
    {
        return Email::fromTemplate($this->template, 'a@example.de', 'A', [
            'ticket' => '#7',
            'name' => 'Anna',
            'link' => 'https://tds.example/7',
        ], 'reply@example.de');
    }

    /** @return array<string,string> */
    private function texts(array $over = []): array
    {
        return [...$this->template->defaults(), ...$over];
    }

    public function testAChangedTextGoesOutWithTheValuesOfTheMail(): void
    {
        $this->templates->save($this->template, $this->texts(['body' => 'Servus {{name}}']));
        $sent = $this->send($this->mail());
        self::assertSame('Ticket #7: Anna', $sent->subject);
        self::assertStringContainsString('Servus Anna', $sent->htmlBody);
        self::assertStringContainsString('Servus Anna', (string) $sent->textBody);
        self::assertStringNotContainsString('Hallo', $sent->htmlBody);
        self::assertSame('reply@example.de', $sent->replyTo);
    }

    public function testOnlyTheDifferenceIsStored(): void
    {
        $this->templates->save($this->template, $this->texts(['heading' => 'Neu']));
        self::assertSame('{"heading":"Neu"}', $this->store->values['mail-templates/demo:mail']);
        $this->templates->save($this->template, $this->texts());
        self::assertSame([], $this->store->values);
    }

    public function testAnEmptiedHeadingStaysEmpty(): void
    {
        $this->templates->save($this->template, $this->texts(['heading' => '']));
        self::assertStringNotContainsString('<h1', $this->send($this->mail())->htmlBody);
    }

    public function testAMailGoesOutWithoutADatabase(): void
    {
        $this->templates = new MailTemplates(
            ['demo:mail' => $this->template],
            static fn () => throw new \RuntimeException('no database'),
        );
        $log = ini_set('error_log', '/dev/null');
        $sent = $this->send($this->mail());
        ini_set('error_log', (string) $log);
        self::assertStringContainsString('Hallo Anna', $sent->htmlBody);
        self::assertStringContainsString(MailFrame::LOGO_CID, $sent->htmlBody);
    }

    /** @return array<string,array{array<string,mixed>,string}> */
    public static function refusals(): array
    {
        return [
            'unknown placeholder' => [['body' => '{{foo}}'], '{{foo}}'],
            'misspelt placeholder' => [['body' => 'Hallo {{Name}}'], '{{Name}}'],
            'button in the subject' => [['subject' => '{{ticket}} {{button}}'], '{{button}}'],
            'number missing in the subject' => [['subject' => 'Antwort'], '{{ticket}}'],
            'sender text before the number' => [['subject' => '{{name}} {{ticket}}'], '{{ticket}}'],
            'another number before it' => [['subject' => '#1 {{ticket}}'], '{{ticket}}'],
            'empty body' => [['body' => " \n"], 'leer'],
            'no button label' => [['button' => ''], 'Beschriftung'],
            'too long' => [['body' => str_repeat('a', 10001)], '10000'],
            'not a text' => [['body' => ['x']], 'fehlt'],
        ];
    }

    /** @param array<string,mixed> $over */
    #[DataProvider('refusals')]
    public function testRefusesATextThatWouldBreakTheMail(array $over, string $reason): void
    {
        try {
            $this->templates->save($this->template, $this->texts($over));
            self::fail('saved');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
        }
        self::assertSame([], $this->store->values);
    }

    public function testEveryMailGetsLogoAndFooterOnce(): void
    {
        $sent = $this->send(new Email('a@example.de', '', 'Alt', '<p>Von einem Modul ohne Vorlagen</p><p>Zweite &amp; Zeile</p>'));
        self::assertSame(1, substr_count($sent->htmlBody, MailFrame::LOGO_CID));
        self::assertStringContainsString('Impressum', $sent->htmlBody);
        self::assertStringContainsString("Von einem Modul ohne Vorlagen\n\nZweite & Zeile", (string) $sent->textBody);
        self::assertStringContainsString('Impressum: https://', (string) $sent->textBody);
    }

    public function testAFinishedDocumentStaysAsItIs(): void
    {
        $sent = $this->send(new Email('a@example.de', '', 'Fertig', '<!DOCTYPE html><html><body>x</body></html>', 'x'));
        self::assertSame('<!DOCTYPE html><html><body>x</body></html>', $sent->htmlBody);
        self::assertSame('x', $sent->textBody);
    }

    public function testOwnLogoAndFooter(): void
    {
        $this->templates->saveFrame(['logo_url' => 'https://example.de/logo.png', 'footer' => 'Muster GmbH <b>']);
        $html = $this->send($this->mail())->htmlBody;
        self::assertStringContainsString('src="https://example.de/logo.png"', $html);
        self::assertStringNotContainsString(MailFrame::LOGO_CID, $html);
        self::assertStringContainsString('Muster GmbH &lt;b&gt;', $html);

        $this->templates->saveFrame(['logo_url' => '', 'footer' => '']);
        self::assertSame([], $this->store->values, 'empty fields bring the defaults back');
    }

    public function testEnglishMailsHaveAnEnglishFooter(): void
    {
        $english = new Email('a@example.de', '', 'Hello', '<p>Hello</p>', 'Hello', lang: 'en');
        $sent = $this->send($english);
        self::assertStringContainsString('Legal notice', $sent->htmlBody);
        self::assertStringContainsString('Legal notice', (string) $sent->textBody);
        self::assertStringNotContainsString('Impressum<', $sent->htmlBody);
        self::assertStringContainsString('Impressum<', $this->send($this->mail())->htmlBody);

        // Saved by a panel without the English field: one footer for both, as before.
        $this->templates->saveFrame(['footer' => 'Muster GmbH']);
        self::assertStringContainsString('Muster GmbH', $this->send($english)->htmlBody);

        $this->templates->saveFrame(['footer' => 'Muster GmbH', 'footer_en' => 'Muster Ltd']);
        self::assertStringContainsString('Muster Ltd', $this->send($english)->htmlBody);
        $this->templates->saveFrame(['footer' => 'Muster AG']);
        self::assertSame(['Muster AG', 'Muster Ltd'], array_slice(array_values($this->templates->frameTexts()), 1));

        $this->templates->saveFrame(['footer' => 'Muster GmbH', 'footer_en' => '']);
        self::assertSame(MailFrame::DEFAULT_FOOTER_EN, $this->templates->frameTexts()['footer_en']);
        $this->templates->saveFrame(['footer' => '', 'footer_en' => '']);
        self::assertSame([], $this->store->values);
    }

    public function testRefusesALogoThatIsNotHttps(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->templates->saveFrame(['logo_url' => 'javascript:alert(1)']);
    }

    public function testTheLogoTravelsInsideTheMail(): void
    {
        $raw = '';
        $symfony = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $symfony->method('send')->willReturnCallback(static function ($message) use (&$raw): void {
            $raw = $message->toString();
        });
        $this->transport = new RecordingMailer();
        (new BrandedMailer(new SmtpMailer($symfony, 'von@example.de', 'TDS'), $this->templates))->send($this->mail());
        self::assertStringContainsString('Content-Type: image/png', $raw);
        self::assertStringNotContainsString(MailFrame::LOGO_CID, $raw, 'the reference points at the real content id');
        self::assertStringContainsString('Content-Type: text/plain', $raw);
    }

    /** The rule an admin's text has to pass must hold for every shipped default. */
    public function testEveryShippedTemplateCanBeSavedAndRendersCompletely(): void
    {
        $shipped = Bootstrap::createApp(dirname(__DIR__))->getContainer()->get(MailTemplates::class);
        self::assertArrayHasKey('contact-tickets:new', $shipped->all());
        foreach ($shipped->all() as $id => $template) {
            self::assertSame($template->defaults(), $shipped->validated($template, $template->defaults()), $id);
            self::assertNotContains(MailTemplateRenderer::BUTTON, array_keys($template->samples()), $id);
            $mail = MailTemplateRenderer::render($template, $template->samples());
            self::assertStringNotContainsString('{{', $mail['subject'] . $mail['html'] . $mail['text'], $id);
            if ($template->button !== '') {
                self::assertArrayHasKey($template->buttonPlaceholder, $template->samples(), $id);
                self::assertStringContainsString($template->button, $mail['html'], $id);
            }
        }
    }
}
