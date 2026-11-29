<?php

namespace App\Twig;

use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `watch_time(seconds)` → a translated "152d 11h 16m" label for a Tautulli
 * watch duration. Matches Tautulli's own Users page: days, hours and minutes,
 * rounded to the nearest minute, leading zero units dropped. The Tautulli
 * page's JS `fmtDuration` follows the same rules for chart axes and tooltips.
 */
final class WatchTimeExtension extends AbstractExtension
{
    public function __construct(private readonly TranslatorInterface $translator) {}

    public function getFilters(): array
    {
        return [new TwigFilter('watch_time', [$this, 'format'])];
    }

    public function format(int|string|null $seconds): string
    {
        $p = self::parts((int) $seconds);
        if ($p['d'] > 0) {
            return $this->translator->trans('tautulli.watch_time.dhm', $p);
        }
        if ($p['h'] > 0) {
            return $this->translator->trans('tautulli.watch_time.hm', ['h' => $p['h'], 'm' => $p['m']]);
        }
        return $this->translator->trans('tautulli.watch_time.m', ['m' => $p['m']]);
    }

    /**
     * Pure: seconds → whole days / hours / minutes after rounding to the
     * nearest minute. Non-positive input is zero.
     *
     * @return array{d:int,h:int,m:int}
     */
    public static function parts(int $seconds): array
    {
        $minutes = $seconds > 0 ? (int) round($seconds / 60) : 0;
        return [
            'd' => intdiv($minutes, 1440),
            'h' => intdiv($minutes % 1440, 60),
            'm' => $minutes % 60,
        ];
    }
}
