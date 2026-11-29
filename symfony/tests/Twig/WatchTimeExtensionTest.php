<?php

namespace App\Tests\Twig;

use App\Twig\WatchTimeExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * `watch_time` formats a Tautulli duration (seconds) the way Tautulli's own
 * Users page does: days, hours, minutes, rounded to the NEAREST minute.
 * Prismarr used to print hours only and floor the minutes, so a 152-day total
 * read "3659h 16m" and 380h 3m 55s read "380h 3m" against Tautulli's "4 mins".
 */
final class WatchTimeExtensionTest extends TestCase
{
    public function testPartsRoundToTheNearestMinuteAndCarryIntoDays(): void
    {
        // Values captured from a live Tautulli 2.19 users table.
        self::assertSame(['d' => 152, 'h' => 11, 'm' => 16], WatchTimeExtension::parts(13173383));
        self::assertSame(['d' => 15, 'h' => 20, 'm' => 4], WatchTimeExtension::parts(1368235)); // 3m 55s → 4m
        self::assertSame(['d' => 0, 'h' => 18, 'm' => 22], WatchTimeExtension::parts(66090));

        self::assertSame(['d' => 0, 'h' => 0, 'm' => 0], WatchTimeExtension::parts(29));
        self::assertSame(['d' => 0, 'h' => 0, 'm' => 1], WatchTimeExtension::parts(30));
        self::assertSame(['d' => 1, 'h' => 0, 'm' => 0], WatchTimeExtension::parts(86370)); // 23h 59m 30s
        self::assertSame(['d' => 0, 'h' => 0, 'm' => 0], WatchTimeExtension::parts(0));
        self::assertSame(['d' => 0, 'h' => 0, 'm' => 0], WatchTimeExtension::parts(-5));
    }

    public function testFormatPicksTheShortestKeyThatKeepsTheLeadingUnit(): void
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $key, array $p = []): string => $key . json_encode($p),
        );
        $ext = new WatchTimeExtension($translator);

        self::assertSame('tautulli.watch_time.dhm{"d":152,"h":11,"m":16}', $ext->format(13173383));
        self::assertSame('tautulli.watch_time.dhm{"d":2,"h":0,"m":5}', $ext->format(173100));
        self::assertSame('tautulli.watch_time.hm{"h":18,"m":22}', $ext->format('66090'));
        self::assertSame('tautulli.watch_time.m{"m":45}', $ext->format(2700));
        self::assertSame('tautulli.watch_time.m{"m":0}', $ext->format(null));
    }
}
