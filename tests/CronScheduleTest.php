<?php
declare(strict_types=1);

namespace Tds\CoreFrontendApi\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tds\CoreFrontendApi\Jobs\CronSchedule;

final class CronScheduleTest extends TestCase
{
    /** @return array<string,array{0:string,1:string,2:string}> */
    public static function times(): array
    {
        return [
            'every five minutes' => ['*/5 * * * *', '2026-12-28 10:02:30', '2026-12-28 10:05'],
            'never the current minute' => ['*/5 * * * *', '2026-12-28 10:05:00', '2026-12-28 10:10'],
            'daily, tomorrow' => ['30 6 * * *', '2026-12-28 06:30:00', '2026-12-29 06:30'],
            'weekdays' => ['0 8 * * 1-5', '2026-12-25 09:00:00', '2026-12-28 08:00'],
            'Sunday as 7' => ['0 8 * * 7', '2026-12-28 09:00:00', '2027-01-03 08:00'],
            'first of the month' => ['0 0 1 * *', '2026-12-28 09:00:00', '2027-01-01 00:00'],
            'day or weekday' => ['0 0 1 * 3', '2026-12-28 09:00:00', '2026-12-30 00:00'],
            'list and range' => ['5,10 8-9 * * *', '2026-12-28 09:07:00', '2026-12-28 09:10'],
            'leap day' => ['0 0 29 2 *', '2026-12-28 09:00:00', '2028-02-29 00:00'],
            'skips the hour spring takes' => ['30 2 * * *', '2027-03-28 01:00:00', '2027-03-29 02:30'],
            'stays at eight across the change' => ['0 8 * * *', '2027-03-27 09:00:00', '2027-03-28 08:00'],
        ];
    }

    #[DataProvider('times')]
    public function testNext(string $cron, string $after, string $expected): void
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $next = CronSchedule::parse($cron)->next((new \DateTimeImmutable($after, $zone))->getTimestamp());
        self::assertSame($expected, (new \DateTimeImmutable('@' . $next))->setTimezone($zone)->format('Y-m-d H:i'));
    }

    /** @return array<string,array{0:string}> */
    public static function nonsense(): array
    {
        return ['empty' => [''], 'four fields' => ['* * * *'], 'minute 60' => ['60 * * * *'], 'words' => ['0 8 * * mon'],
            'backwards' => ['0 9-8 * * *'], 'step 0' => ['*/0 * * * *'], '30 February' => ['0 0 30 2 *'], 'newline' => ["* * * * *\n* * * * *"]];
    }

    #[DataProvider('nonsense')]
    public function testRejects(string $cron): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CronSchedule::parse($cron);
    }
}
