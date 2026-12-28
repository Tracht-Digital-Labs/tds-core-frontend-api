<?php
declare(strict_types=1);

namespace Tds\CoreFrontendApi\Tests;

use DI\Container;
use PDO;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;
use Tds\CoreFrontendApi\Jobs\JobRoutes;
use Tds\CoreFrontendApi\Jobs\JobRunner;
use Tds\CoreFrontendApi\Seo\SeoMonitor;
use Tds\CoreFrontendApi\Seo\SeoRoutes;
use Tds\Frontend\Contract\ScheduledJob;
use Tds\Frontend\Contract\UserContext;

/** The scheduler and the page monitor against a real MySQL (TDS_TEST_DB_DSN, an empty database). */
final class JobRunnerTest extends TestCase
{
    private const NOW = 1_800_000_000; // 2027-01-15 09:00 Berlin
    private const TABLES = ['app_job', 'app_job_tick', 'app_seo_page', 'app_seo_site', 'jobs_phinxlog'];

    private PDO $pdo;
    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void
    {
        $dsn = getenv('TDS_TEST_DB_DSN') ?: '';
        if ($dsn === '') {
            self::markTestSkipped('Set TDS_TEST_DB_DSN to run the scheduler test.');
        }
        $this->pdo = self::connect();
        $this->drop();
        preg_match('/dbname=([^;]+)/', $dsn, $m);
        $dir = sys_get_temp_dir() . '/tds-job-migrations';
        @mkdir($dir);
        foreach (['20260826010002_core_create_jobs', '20260826010003_core_create_seo'] as $file) {
            copy(dirname(__DIR__) . "/migrations/{$file}.php", "{$dir}/{$file}.php");
        }
        (new Manager(new Config([
            'paths' => ['migrations' => $dir],
            'environments' => ['default_migration_table' => 'jobs_phinxlog', 'default_environment' => 'test',
                'test' => ['adapter' => 'mysql', 'connection' => $this->pdo, 'name' => $m[1] ?? 'test']],
        ]), new StringInput(' '), new NullOutput()))->migrate('test');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->drop();
        }
    }

    private static function connect(): PDO
    {
        return new PDO((string) getenv('TDS_TEST_DB_DSN'), getenv('TDS_TEST_DB_USER') ?: null, getenv('TDS_TEST_DB_PASS') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    private function drop(): void
    {
        foreach (self::TABLES as $table) {
            $this->pdo->exec("DROP TABLE IF EXISTS {$table}");
        }
    }

    /** @param array<string,\Closure> $work by id */
    private function runner(array $work, string $schedule = '*/5 * * * *', ?PDO $pdo = null): JobRunner
    {
        $jobs = [];
        foreach ($work as $id => $run) {
            $jobs[$id] = new ScheduledJob($id, "Titel {$id}", '', $schedule, function () use ($id, $run): string {
                $this->ran[] = $id;
                return (string) $run();
            });
        }
        return new JobRunner($pdo ?? $this->pdo, $jobs);
    }

    /** @return array<string,mixed> */
    private function row(string $key): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM app_job WHERE job_key = :k');
        $stmt->execute([':k' => $key]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function testRunsWhatIsDueOnceAndPlansTheNextRun(): void
    {
        $runner = $this->runner(['m:mail' => static fn () => '3 Mails']);
        self::assertSame(0, $runner->tick('extern', self::NOW), 'a new job waits for its slot');
        self::assertSame(1, $runner->tick('extern', self::NOW + 300));
        self::assertSame(0, $runner->tick('extern', self::NOW + 330), 'not due again');
        $row = $this->row('m:mail');
        self::assertSame(['3 Mails', 1, self::NOW + 600, null], [$row['last_message'], (int) $row['last_ok'], (int) $row['next_run'], $row['lease_until']]);

        // An hour without a tick is one run, not twelve.
        self::assertSame(1, $runner->tick('extern', self::NOW + 4000));
        self::assertSame(self::NOW + 4200, (int) $this->row('m:mail')['next_run']);
        self::assertSame(['m:mail', 'm:mail'], $this->ran);
    }

    public function testTicksCloseTogetherDoNothing(): void
    {
        $runner = $this->runner(['m:a' => static fn () => '']);
        $runner->tick('extern', self::NOW + 295);
        self::assertSame(0, $runner->tick('extern', self::NOW + 301));
        self::assertSame(1, $runner->tick('request', self::NOW + 301), 'each caller has its own clock');
    }

    public function testAFailingJobDoesNotStopTheNext(): void
    {
        $runner = $this->runner(['m:bad' => static fn () => throw new \RuntimeException('Postfach zu'), 'm:good' => static fn () => 'ok']);
        $runner->tick('extern', self::NOW);
        $log = ini_set('error_log', '/dev/null');
        self::assertSame(2, $runner->tick('extern', self::NOW + 300));
        ini_set('error_log', (string) $log);
        self::assertSame(['Postfach zu', 0], [$this->row('m:bad')['last_message'], (int) $this->row('m:bad')['last_ok']]);
        self::assertSame('ok', $this->row('m:good')['last_message']);
    }

    public function testTwoTicksAtOnceRunAJobOnce(): void
    {
        $other = $this->runner(['m:a' => static fn () => 'second'], '*/5 * * * *', self::connect());
        $inner = null;
        $runner = $this->runner(['m:a' => function () use ($other, &$inner): string {
            // While the first run holds the job, the next slot comes and somebody presses the button.
            $inner = [$other->tick('request', self::NOW + 310), $other->runNow((int) $this->row('m:a')['id'])];
            return 'first';
        }]);
        $runner->tick('extern', self::NOW);
        self::assertSame(1, $runner->tick('extern', self::NOW + 300));
        self::assertSame(0, $inner[0]);
        self::assertSame('first', $this->row('m:a')['last_message']);
    }

    public function testARunThatDiedIsPickedUpAtALaterSlot(): void
    {
        $runner = $this->runner(['m:a' => static fn () => 'da']);
        $runner->tick('extern', self::NOW);
        $this->pdo->exec('UPDATE app_job SET lease_until = ' . (self::NOW + 400) . ', last_started = ' . self::NOW . ', next_run = ' . (self::NOW + 300));
        self::assertSame(0, $runner->tick('extern', self::NOW + 350));
        self::assertSame(1, $runner->tick('extern', self::NOW + 401));
        self::assertSame('da', $this->row('m:a')['last_message']);
    }

    public function testSwitchedOffAndOwnSchedules(): void
    {
        $runner = $this->runner(['m:a' => static fn () => 'x']);
        $job = $runner->all()[0];
        $runner->save($job['id'], ['schedule' => null, 'enabled' => false]);
        self::assertSame(0, $runner->tick('extern', time() + 3600));
        self::assertTrue($runner->runNow($job['id']), 'by hand it still runs');
        self::assertFalse($runner->all()[0]['enabled']);

        $runner->save($job['id'], ['schedule' => '0 6 * * *', 'enabled' => true]);
        self::assertSame('06:00', (new \DateTimeImmutable('@' . $runner->all()[0]['nextRun']))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('H:i'));
        self::assertFalse($runner->delete($job['id']));
    }

    public function testAJobOfAMissingModuleRests(): void
    {
        $this->runner(['old:a' => static fn () => ''])->tick('extern', self::NOW);
        $now = $this->runner(['m:a' => static fn () => '']);
        self::assertSame(0, $now->tick('request', self::NOW + 300));
        self::assertSame(['Titel m:a'], array_column($now->all(), 'title'));
    }

    // --- routes

    private function call(string $method, string $path, ?array $body = null, bool $admin = true): ResponseInterface
    {
        $user = $this->createMock(UserContext::class);
        $user->method('isAuthenticated')->willReturn($admin);
        $user->method('isAdmin')->willReturn($admin);
        $c = new Container([UserContext::class => $user, JobRunner::class => $this->runner(['m:a' => static fn () => 'gelaufen']),
            SeoMonitor::class => new SeoMonitor($this->pdo, static fn (): array => ['status' => 404, 'body' => '', 'type' => ''])]);
        $app = AppFactory::create(null, $c);
        JobRoutes::register($app, $c);
        SeoRoutes::register($app, $c);
        return $app->handle((new ServerRequestFactory())->createServerRequest($method, $path)->withParsedBody($body));
    }

    public function testAnAdminCreatesEditsAndDeletesAJob(): void
    {
        $body = ['title' => 'Sicherung', 'url' => 'https://example.com/backup', 'schedule' => '0 3 * * *', 'enabled' => true];
        $id = json_decode((string) $this->call('POST', '/admin/jobs', $body)->getBody(), true)['id'];
        $jobs = json_decode((string) $this->call('GET', '/admin/jobs')->getBody(), true)['jobs'];
        self::assertSame(['Titel m:a', 'Sicherung'], array_column($jobs, 'title'));
        self::assertSame([true, '0 3 * * *', 'https://example.com/backup'], [$jobs[1]['custom'], $jobs[1]['schedule'], $jobs[1]['url']]);

        $once = time() + 3600;
        self::assertSame(200, $this->call('PUT', "/admin/jobs/{$id}", ['schedule' => '', 'runAt' => $once] + $body)->getStatusCode());
        $jobs = json_decode((string) $this->call('GET', '/admin/jobs')->getBody(), true)['jobs'];
        self::assertSame(['', $once], [$jobs[1]['schedule'], $jobs[1]['nextRun']]);
        // Switching off needs no date.
        self::assertSame(200, $this->call('PUT', "/admin/jobs/{$id}", ['schedule' => '', 'enabled' => false] + $body)->getStatusCode());
        $jobs = json_decode((string) $this->call('GET', '/admin/jobs')->getBody(), true)['jobs'];
        self::assertSame([false, null], [$jobs[1]['enabled'], $jobs[1]['nextRun']]);
        self::assertSame(200, $this->call('DELETE', "/admin/jobs/{$id}")->getStatusCode());
        self::assertSame(409, $this->call('DELETE', "/admin/jobs/{$jobs[0]['id']}")->getStatusCode());
        self::assertSame(200, $this->call('POST', "/admin/jobs/{$jobs[0]['id']}/run")->getStatusCode());
        self::assertSame(['m:a'], $this->ran);
    }

    public function testRefusesBadInputAndStrangers(): void
    {
        $ok = ['title' => 'X', 'url' => 'https://example.com/', 'schedule' => '0 3 * * *'];
        foreach ([['schedule' => 'nie'], ['url' => 'http://example.com/'], ['title' => ' '], ['schedule' => ''], ['schedule' => '', 'runAt' => 5]] as $bad) {
            self::assertSame(422, $this->call('POST', '/admin/jobs', $bad + $ok)->getStatusCode(), json_encode($bad));
        }
        self::assertSame(404, $this->call('PUT', '/admin/jobs/999', $ok)->getStatusCode());
        self::assertSame(401, $this->call('GET', '/admin/jobs', null, false)->getStatusCode());
        self::assertSame(401, $this->call('POST', '/admin/jobs', $ok, false)->getStatusCode());
        // Anyone may tick, and learns nothing from it.
        self::assertSame('{"ok":true}', (string) $this->call('GET', '/jobs/tick', null, false)->getBody());
        self::assertSame(['request' => null, 'extern' => true], array_map(static fn (?int $at) => $at === null ? null : true, $this->runner([])->heartbeat()));
    }

    // --- page monitor

    public function testTheListOfSitesIsCheckedAndForAdminsOnly(): void
    {
        $count = fn (): int => count(json_decode((string) $this->call('GET', '/admin/seo')->getBody(), true)['sites']);
        $before = $count();
        self::assertGreaterThan(0, $before);
        $ok = ['origin' => 'https://Beispiel.de/', 'name' => 'Beispiel', 'indexnowKey' => 'abcdefgh12'];
        foreach ([['origin' => 'http://beispiel.de'], ['origin' => 'https://beispiel.de/seite'], ['name' => ' '], ['indexnowKey' => 'kurz']] as $bad) {
            self::assertSame(422, $this->call('PUT', '/admin/seo/sites', ['sites' => [$bad + $ok]])->getStatusCode(), json_encode($bad));
        }
        // A body without the list must not read as "delete all".
        self::assertSame(422, $this->call('PUT', '/admin/seo/sites', [])->getStatusCode());
        self::assertSame(422, $this->call('PUT', '/admin/seo/sites', null)->getStatusCode());
        foreach ([['GET', '/admin/seo'], ['PUT', '/admin/seo/sites'], ['POST', '/admin/seo/pages/1/check']] as [$method, $path]) {
            self::assertSame(401, $this->call($method, $path, ['sites' => []], false)->getStatusCode());
        }
        self::assertSame($before, $count());
        self::assertSame(404, $this->call('POST', '/admin/seo/pages/999/check')->getStatusCode());
        self::assertSame(200, $this->call('PUT', '/admin/seo/sites', ['sites' => [$ok]])->getStatusCode());
        $sites = json_decode((string) $this->call('GET', '/admin/seo')->getBody(), true)['sites'];
        self::assertSame(['https://beispiel.de'], array_column($sites, 'origin'));
    }

    public function testTheMonitorChecksPagesAndReportsOnlyChanges(): void
    {
        $this->pdo->exec("DELETE FROM app_seo_site WHERE origin <> 'https://blog.tracht-digital.de'");
        $o = 'https://blog.tracht-digital.de';
        $html = static fn (string $t): string => "<html lang='de'><head><title>{$t}</title></head><body><main><h1>{$t}</h1></main></body></html>";
        $web = [
            "{$o}/robots.txt" => "User-agent: *\nAllow: /\n\nUser-agent: GPTBot\nUser-agent: ClaudeBot\nDisallow: /\n\nSitemap: {$o}/sitemap.xml",
            "{$o}/sitemap.xml" => "<sitemapindex><sitemap><loc>{$o}/s1.xml</loc></sitemap><sitemap><loc>https://fremd.example/s.xml</loc></sitemap></sitemapindex>",
            "{$o}/s1.xml" => "<urlset><url><loc>{$o}/a</loc></url><url><loc>{$o}/weg</loc></url><url><loc>https://fremd.example/x</loc></url></urlset>",
            "{$o}/a" => $html('Alt'),
        ];
        $posts = [];
        $monitor = new SeoMonitor($this->pdo, static function (string $url, ?string $json) use (&$web, &$posts): array {
            if ($json !== null) {
                $posts[] = json_decode($json, true)['urlList'];
                return ['status' => 200, 'body' => '', 'type' => ''];
            }
            return isset($web[$url]) ? ['status' => 200, 'body' => $web[$url], 'type' => ''] : ['status' => 404, 'body' => '', 'type' => ''];
        });

        self::assertSame('2 Seiten geprüft, 0 Änderungen an Suchmaschinen gemeldet.', $monitor->run(self::NOW));
        $view = $monitor->overview();
        self::assertSame(
            ['Die robots.txt sperrt KI-Dienste aus: GPTBot, ClaudeBot.', 'Die llms.txt fehlt. Sie erklärt KI-Diensten, was die Website bietet.'],
            array_column($view['sites'][0]['issues'], 'text'),
        );
        self::assertSame(["{$o}/a", "{$o}/weg"], array_column($view['pages'], 'url'));
        self::assertSame(['seo' => 0, 'geo' => 0, 'aeo' => 0], $view['pages'][1]['scores']);
        self::assertGreaterThan(0, $view['pages'][0]['scores']['seo']);
        self::assertSame('0 Seiten geprüft, 0 Änderungen an Suchmaschinen gemeldet.', $monitor->run(self::NOW + 600));

        // An hour later there is a new article, and one address is gone.
        $web["{$o}/s1.xml"] = "<urlset><url><loc>{$o}/a</loc></url><url><loc>{$o}/neu</loc></url></urlset>";
        $web["{$o}/neu"] = $html('Neu');
        $monitor->run(self::NOW + 3700);
        // A day later the old article changed.
        $web["{$o}/a"] = $html('Geändert');
        $monitor->run(self::NOW + 90000);
        self::assertSame([["{$o}/neu"], ["{$o}/a"]], $posts);

        // The site is down: its pages stay.
        $web = [];
        $monitor->run(self::NOW + 100000);
        self::assertCount(2, $monitor->overview()['pages']);
        $monitor->saveSites([]);
        self::assertSame(['sites' => [], 'pages' => []], $monitor->overview());
    }
}
