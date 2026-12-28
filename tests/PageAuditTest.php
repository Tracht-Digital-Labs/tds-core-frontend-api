<?php
declare(strict_types=1);

namespace Tds\CoreFrontendApi\Tests;

use PHPUnit\Framework\TestCase;
use Tds\CoreFrontendApi\Seo\PageAudit;

final class PageAuditTest extends TestCase
{
    private const URL = 'https://blog.example.de/website-kosten';

    private static function page(string $body = '', string $head = '', string $schema = ''): string
    {
        $schema = $schema !== '' ? $schema : '{"@graph":[{"@type":"BlogPosting","author":{"@type":"Person","name":"A"},"dateModified":"2026-12-01"},'
            . '{"@type":"BreadcrumbList"},{"@type":"FAQPage","mainEntity":[]}]}';
        return '<!doctype html><html lang="de"><head><title>Was kostet eine Website für Handwerker?</title>'
            . '<meta name="description" content="' . str_repeat('Größe und Preis ', 6) . '">'
            . '<link rel="canonical" href="' . self::URL . '"><meta property="og:image" content="x">'
            . '<script type="application/ld+json">' . $schema . '</script>' . $head . '</head><body><main><h1>Kosten</h1>'
            . '<p>Eine einfache Website kostet zwischen tausend und dreitausend Euro im Jahr.</p>'
            . '<h2>Was kostet der Betrieb?</h2><p>' . str_repeat('Wort ', 120) . '<a href="https://destatis.de/x">Quelle</a></p>'
            . $body . '</main></body></html>';
    }

    /** @return list<string> */
    private static function texts(string $html): array
    {
        return array_column(PageAudit::check(self::URL, $html, strtotime('2026-12-28'))['issues'], 'text');
    }

    public function testAGoodArticleHasNoIssues(): void
    {
        $audit = PageAudit::check(self::URL, self::page(), strtotime('2026-12-28'));
        self::assertSame([], $audit['issues']);
        self::assertSame(['seo' => 100, 'geo' => 100, 'aeo' => 100], $audit['scores']);
        self::assertSame('Was kostet eine Website für Handwerker?', $audit['title']);
        self::assertTrue($audit['indexable']);
    }

    public function testNamesWhatIsMissing(): void
    {
        self::assertSame(
            ['Die Seite hat 2 Hauptüberschriften (h1), richtig ist eine.', 'Einem Bild fehlt die Beschreibung (alt).'],
            self::texts(self::page('<h1>x</h1><img src="a"><img src="b" alt="">')),
        );
        self::assertSame(['Die Seite steht in der Sitemap, ist aber auf „noindex“ gestellt.'], self::texts(self::page('', '<meta name="robots" content="noindex">')));
        self::assertSame(['Ein Block strukturierter Daten (JSON-LD) ist beschädigt.'], self::texts(self::page('', '<script type="application/ld+json">{oops</script>')));
    }

    public function testAnArticleNeedsAuthorDateAndAnswers(): void
    {
        $audit = PageAudit::check(self::URL, self::page('', '', '[{"@type":"Article","datePublished":"2024-01-01"},{"@type":"BreadcrumbList"}]'), strtotime('2026-12-28'));
        self::assertSame(['geo', 'geo', 'aeo'], array_column($audit['issues'], 'area'));
        self::assertSame(['seo' => 100, 'geo' => 86, 'aeo' => 90], $audit['scores']);
    }

    public function testAnEmptyAnswerIsNoCrash(): void
    {
        self::assertContains('Der Seitentitel fehlt.', self::texts(''));
    }

    public function testTeasersAroundAnArticleDoNotCountAsAChange(): void
    {
        $with = static fn (string $aside): string => str_replace(['<main>', '</main>'], ['<main><article>', "</article>{$aside}</main>"], self::page());
        $hash = static fn (string $html): string => PageAudit::check(self::URL, $html)['hash'];
        self::assertSame($hash($with('<aside>Neu: A</aside>')), $hash($with('<aside>Neu: B</aside>')));
        self::assertNotSame($hash(self::page()), $hash(self::page('<p>mehr</p>')));
    }
}
