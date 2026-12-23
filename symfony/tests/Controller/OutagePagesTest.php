<?php

namespace App\Tests\Controller;

use App\Entity\Setting;
use App\Service\HealthService;
use App\Service\Media\JellyseerrClient;
use App\Service\Media\ProwlarrClient;
use App\Service\Media\SonarrClient;
use App\Service\Media\TautulliClient;
use App\Tests\AbstractWebTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Review 2026-12-22, M20-M23 + lib-4: pages of a service that is down must say
 * so instead of showing an empty list. Real clients and hosts that don't
 * exist. Each page is loaded twice: the second load meets the open breaker.
 */
#[AllowMockObjectsWithoutExpectations]
class OutagePagesTest extends AbstractWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['prowlarr', 'jellyseerr', 'sabnzbd', 'nzbget', 'tautulli', 'tracearr'] as $s) {
            $this->em()->persist(new Setting($s . '_url', 'http://' . $s . '.invalid'));
            $this->em()->persist(new Setting($s . '_api_key', 'k'));
        }
        $this->em()->flush();
    }

    /** The route guard's health probe still says "up": the outage has just begun. */
    private function guardSaysUp(): void
    {
        $health = $this->createMock(HealthService::class);
        $health->method('isHealthy')->willReturn(true);
        $health->method('isConfigured')->willReturn(true);
        $health->method('diagnose')->willReturn(['ok' => true]);
        static::getContainer()->set(HealthService::class, $health);
    }

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        foreach (['films', 'films/manquants', 'films/cutoff', 'films/historique', 'films/blocklist', 'films/collections'] as $p) {
            yield $p => ['/medias/radarr-1/' . $p];
        }
        foreach (['series', 'series/manquants', 'series/cutoff', 'series/historique', 'series/blocklist'] as $p) {
            yield $p => ['/medias/sonarr-1/' . $p];
        }
        foreach (['', '/apps', '/historique', '/systeme', '/logs-page', '/download-clients', '/notifications', '/tags-page', '/general', '/ui', '/tasks', '/backups', '/updates'] as $p) {
            yield 'prowlarr' . $p => ['/prowlarr' . $p];
        }
        foreach (['/mises-a-jour', '/sauvegardes', '/notifications', '/exclusions', '/suggestions', '/import-bibliotheque', '/renommer', '/qualite', '/profils-delai', '/formats', '/auto-tags', '/tags', '/parametres', '/ui', '/indexeurs', '/clients-telechargement', '/listes-import', '/commandes', '/taches', '/logs', '/stats', '/dossiers-racine', '/gestion-medias', '/chemins-distants', '/metadata', '/filtres-personnalises'] as $p) {
            yield 'radarr' . $p => ['/medias/radarr-1/radarr' . $p];
        }
        foreach (['/mises-a-jour', '/sauvegardes', '/notifications', '/exclusions', '/import-bibliotheque', '/qualite', '/profils-delai', '/formats', '/auto-tags', '/tags', '/parametres', '/ui', '/indexeurs', '/clients-telechargement', '/listes-import', '/commandes', '/taches', '/logs', '/stats', '/dossiers-racine', '/gestion-medias', '/chemins-distants', '/metadata', '/filtres-personnalises', '/historique', '/blocklist', '/manquants', '/cutoff', '/calendrier'] as $p) {
            yield 'sonarr' . $p => ['/medias/sonarr-1/sonarr' . $p];
        }
        yield 'radarr system' => ['/medias/radarr-1/radarr/systeme'];
        yield 'sonarr system' => ['/medias/sonarr-1/series/systeme'];
        yield 'seerr'         => ['/jellyseerr'];
        yield 'seerr users'   => ['/jellyseerr/utilisateurs'];
        yield 'sabnzbd hist.' => ['/usenet/sabnzbd/history'];
        yield 'nzbget hist.'  => ['/usenet/nzbget/history'];
    }

    #[DataProvider('pages')]
    public function testThePageSaysTheServiceIsDown(string $url): void
    {
        $this->guardSaysUp();
        $this->client->disableReboot(); // clients are still reset between the two requests
        foreach (['the failing call', 'the open breaker'] as $case) {
            $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful();
            $this->assertSelectorExists('.page-body .alert-danger', $case);
        }
    }

    public function testTheCalendarSaysSoTwice(): void
    {
        foreach ([1, 2] as $load) {
            $this->client->request('GET', '/calendrier');
            $this->assertSelectorTextContains('.page-body .alert', 'Radarr', 'load ' . $load);
        }
    }

    /** An empty calendar file would make a calendar app delete every event. */
    public function testTheCalendarFileIsNotServedEmpty(): void
    {
        $this->client->request('GET', '/calendrier.ics');
        $this->assertResponseStatusCodeSame(503);
        $this->assertResponseHasHeader('Retry-After');
        $this->assertStringNotContainsString('BEGIN:VCALENDAR', (string) $this->client->getResponse()->getContent());
    }

    /** The queue works, only the history call fails: keep the page and say so in the preview. */
    public function testAFailedUsenetHistoryDoesNotHideTheQueue(): void
    {
        $this->guardSaysUp();
        $this->client->request('GET', '/usenet/sabnzbd');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('.alert-danger[data-reason]');
        $this->assertSelectorExists('[data-usenet-bulk-bar]');
        $this->assertSelectorTextContains('[data-usenet-history-error]', 'could not be loaded');
    }

    /** @param list<array<string, mixed>> $episodes */
    private function quietSonarr(array $episodes): void
    {
        $s = $this->createMock(SonarrClient::class);
        $s->method('withInstance')->willReturnSelf();
        $s->method('getCalendar')->willReturn($episodes);
        $s->method('getLastError')->willReturn(null);
        static::getContainer()->set(SonarrClient::class, $s);
    }

    public function testTheUpcomingCardIsNotEmptyWhenOneServiceIsDown(): void
    {
        $this->guardSaysUp();
        $this->quietSonarr([]);
        $this->client->request('GET', '/tableau-de-bord/widget/upcoming');
        $this->assertResponseStatusCodeSame(502);
    }

    public function testAnIncompleteUpcomingCardSaysSo(): void
    {
        $this->guardSaysUp();
        $this->quietSonarr([['seriesId' => 1, 'seriesTitle' => 'Show', 'title' => 'Pilot', 'season' => 1, 'episode' => 1, 'airDate' => new \DateTimeImmutable('+1 day')]]);
        $this->client->request('GET', '/tableau-de-bord/widget/upcoming');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-upcoming-partial]');
    }

    public function testSeerrIssuesThatDidNotLoadAreNotNoIssues(): void
    {
        $this->guardSaysUp();
        $s = $this->createMock(JellyseerrClient::class);
        $s->method('getAbout')->willReturn(['version' => '3']);
        $s->method('getIssues')->willReturn(['pageInfo' => [], 'results' => []]);
        $s->method('getLastError')->willReturn(['code' => 500, 'method' => 'GET', 'path' => '/api/v1/issue', 'message' => 'HTTP 500']);
        static::getContainer()->set(JellyseerrClient::class, $s);
        $this->client->request('GET', '/jellyseerr/issues');
        $this->assertSelectorExists('.page-body .alert-danger');
    }

    public function testASeerrUserIsNotCalledMissingDuringAnOutage(): void
    {
        $this->guardSaysUp();
        $this->client->request('GET', '/jellyseerr/utilisateurs/5');
        $this->assertResponseRedirects('/jellyseerr/utilisateurs');
    }

    /** @return iterable<string, array{string}> */
    public static function lookups(): iterable
    {
        yield 'films'  => ['/medias/radarr-1/films/lookup?term=dune'];
        yield 'series' => ['/medias/sonarr-1/series/lookup?term=dune'];
    }

    #[DataProvider('lookups')]
    public function testAFailedLookupIsNotNoResults(string $url): void
    {
        $this->guardSaysUp();
        $this->client->disableReboot();
        foreach ([1, 2] as $load) {
            $this->client->request('GET', $url);
            $this->assertResponseStatusCodeSame(502);
        }
        // The open breaker's own text is for logs: the page gets the translated one.
        $this->assertStringNotContainsString('circuit', (string) $this->client->getResponse()->getContent());
    }

    /** An unread indexer list is not "no indexer configured". */
    public function testNoIndexerWarningNeedsAnAnswer(): void
    {
        $this->guardSaysUp();
        $this->client->request('GET', '/medias/radarr-1/films/warnings');
        $this->assertSame('[]', $this->client->getResponse()->getContent());
    }

    /** @return iterable<string, array{string}> */
    public static function charts(): iterable
    {
        foreach (['plays', 'plays?mode=stream', 'activity-hour', 'activity-dow', 'clients-stream-type', 'plays-source-res', 'plays-stream-res', 'users-stream-type', 'concurrent'] as $p) {
            yield 'tautulli ' . $p => ['/tautulli/api/' . $p];
        }
        yield 'tracearr' => ['/tracearr/api/charts'];
    }

    #[DataProvider('charts')]
    public function testAChartNamesTheReason(string $url): void
    {
        $this->guardSaysUp();
        $this->client->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $this->assertSame('unreachable', json_decode((string) $this->client->getResponse()->getContent(), true)['error'] ?? null);
    }

    public function testAFailedProwlarrSearchIsNotNoResults(): void
    {
        $this->guardSaysUp();
        $this->client->request('GET', '/prowlarr/search?q=dune');
        $this->assertResponseStatusCodeSame(502);
        $this->assertFalse(json_decode((string) $this->client->getResponse()->getContent(), true)['ok']);
    }

    public function testAProwlarrSearchWithoutResultsStillIs(): void
    {
        $this->guardSaysUp();
        $p = $this->createMock(ProwlarrClient::class);
        $p->method('search')->willReturn([]);
        static::getContainer()->set(ProwlarrClient::class, $p);
        $this->client->request('GET', '/prowlarr/search?q=dune');
        $this->assertSame('[]', $this->client->getResponse()->getContent());
    }

    /** @return iterable<string, array{string, string}> */
    public static function panels(): iterable
    {
        foreach (['now-playing', 'stats', 'libraries', 'users', 'history'] as $p) {
            yield 'tautulli ' . $p => ['/tautulli/api/' . $p, 'Unable to reach Tautulli'];
        }
        foreach (['now-playing', 'stats', 'users', 'history'] as $p) {
            yield 'tracearr ' . $p => ['/tracearr/api/' . $p, 'Unable to reach Tracearr'];
        }
    }

    #[DataProvider('panels')]
    public function testAPanelSaysTheServiceIsDown(string $url, string $text): void
    {
        $this->guardSaysUp();
        $this->client->disableReboot();
        foreach ([1, 2] as $load) {
            $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful();
            $this->assertStringContainsString($text, (string) $this->client->getResponse()->getContent(), 'load ' . $load);
        }
    }

    public function testABadTautulliKeyIsNamed(): void
    {
        $this->guardSaysUp();
        $t = $this->createMock(TautulliClient::class);
        $t->method('getActivity')->willReturn(['enabled' => true, 'configured' => true, 'connected' => false, 'error' => 'auth', 'sessions' => []]);
        $t->method('getLibraries')->willReturn([]);
        $t->method('getLastError')->willReturn(['code' => 200, 'message' => 'tautulli result: error']);
        static::getContainer()->set(TautulliClient::class, $t);
        $this->client->disableReboot();
        foreach (['now-playing', 'libraries'] as $p) {
            $this->client->request('GET', '/tautulli/api/' . $p);
            $this->assertStringContainsString('Invalid Tautulli API key', (string) $this->client->getResponse()->getContent(), $p);
        }
    }
}
