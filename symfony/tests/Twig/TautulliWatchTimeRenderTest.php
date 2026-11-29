<?php

namespace App\Tests\Twig;

use App\Service\Media\TautulliClient;
use App\Tests\AbstractWebTestCase;

/**
 * The Users table and the Play Duration stats tiles render watch time like
 * Tautulli's own pages (days + hours + minutes, nearest minute), server-side,
 * so the table never flashes raw seconds before a script reformats it.
 */
class TautulliWatchTimeRenderTest extends AbstractWebTestCase
{
    private function render(string $template, array $vars): string
    {
        return static::getContainer()->get('twig')->render($template, $vars);
    }

    public function testUsersTableShowsTautulliStyleWatchTime(): void
    {
        $users = TautulliClient::normalizeUsersTable(['data' => [
            ['friendly_name' => 'Owner', 'last_seen' => 0, 'plays' => 8408, 'duration' => 13173383],
            ['friendly_name' => 'Guest', 'last_seen' => 0, 'plays' => 570, 'duration' => 1368235],
            ['friendly_name' => 'Short', 'last_seen' => 0, 'plays' => 12, 'duration' => 66090],
        ]]);
        $html = $this->render('tautulli/_users.html.twig', ['users' => $users]);

        self::assertStringContainsString('152d 11h 16m', $html);
        self::assertStringContainsString('15d 20h 4m', $html);
        self::assertStringContainsString('18h 22m', $html);
        self::assertStringNotContainsString('13173383', $html, 'raw seconds must not reach the page');
    }

    public function testDurationStatsTilesShowTautulliStyleWatchTime(): void
    {
        $stats = TautulliClient::normalizeHomeStats([
            ['stat_id' => 'top_users', 'rows' => [
                ['friendly_name' => 'Owner', 'total_plays' => 900, 'total_duration' => 1368235],
            ]],
        ]);
        $html = $this->render('tautulli/_stats.html.twig', ['stats' => $stats, 'metric' => 'duration']);

        self::assertStringContainsString('15d 20h 4m', $html);
        self::assertStringNotContainsString('380h', $html);
    }
}
