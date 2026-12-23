<?php

namespace App\Tests\Service;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Review 2026-11-06 (TQ-8): WorkerModeResetTest covered 5 of ~35
 * ResetInterface services. Under FrankenPHP worker mode every one of them
 * is reset between requests by the services_resetter; each must be
 * buildable from the container and survive reset() twice.
 */
class ResetInterfaceSweepTest extends KernelTestCase
{
    /** @return list<class-string> */
    public static function resettableServices(): array
    {
        $root = realpath(__DIR__ . '/../../src');
        $out  = [];
        $it   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || !str_ends_with($f->getFilename(), '.php')) {
                continue;
            }
            $src = (string) file_get_contents($f->getPathname());
            if (!preg_match('/^namespace\s+([^;]+);/m', $src, $ns)
                || !preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)\b/m', $src, $m)) {
                continue;
            }
            $fqcn = $ns[1] . '\\' . $m[1];
            // Final review #3: resolve through the real class hierarchy, so an
            // implementer that reaches ResetInterface via another interface
            // (UsenetClientInterface) or a parent class is found too.
            if (!class_exists($fqcn) || !is_subclass_of($fqcn, ResetInterface::class) || (new \ReflectionClass($fqcn))->isAbstract()) {
                continue;
            }
            $out[] = $fqcn;
        }
        sort($out);
        return $out;
    }

    public function testEveryResetInterfaceServiceCanBeBuiltAndResetFromTheContainer(): void
    {
        self::bootKernel();
        $classes = self::resettableServices();
        $this->assertGreaterThanOrEqual(30, count($classes), 'the scan must find the services');
        // Final review, Important #3: ResetInterface reached through another
        // interface (UsenetClientInterface extends it) must be found too —
        // TQ-8 named SABnzbd/NZBGet explicitly.
        $this->assertContains(\App\Service\Media\Usenet\SabnzbdClient::class, $classes);
        $this->assertContains(\App\Service\Media\Usenet\NzbgetClient::class, $classes);

        foreach ($classes as $class) {
            $this->assertTrue(is_subclass_of($class, ResetInterface::class), $class);
            $svc = self::getContainer()->get($class);
            $this->assertInstanceOf($class, $svc);
            $svc->reset();
            $svc->reset(); // idempotent
        }
    }

    /** Not per request: clocks only tests move, and flags of the copy that Gluetun's Test button works with. */
    private const KEPT = '/::(?:nowOffset|nowOverride)$|GluetunClient::(?:followRedirects|isProbe)$/';

    /**
     * reset() must undo what a request left behind. Every scalar and array field
     * that can be written is given a value no request starts with.
     */
    public function testResetClearsWhatARequestLeftBehind(): void
    {
        self::bootKernel();
        $left = [];
        foreach (self::resettableServices() as $class) {
            $svc = self::getContainer()->get($class);
            $svc->reset();
            $fields = [];
            foreach ((new \ReflectionClass($class))->getProperties() as $p) {
                $type = $p->getType();
                if ($p->isStatic() || $p->isReadOnly() || !$type instanceof \ReflectionNamedType || !$type->isBuiltin()
                    || preg_match(self::KEPT, $class . '::' . $p->getName()) === 1) {
                    continue;
                }
                $clean = $p->isInitialized($svc) ? $p->getValue($svc) : null;
                $dirty = match ($type->getName()) {
                    'bool'   => !$clean,
                    'int'    => 987654,
                    'float'  => 98765.4,
                    'string' => 'left behind',
                    'array'  => ['left behind' => ['x' => 1]],
                    default  => null,
                };
                if ($dirty !== null) {
                    $fields[] = [$p, $clean, $dirty];
                }
            }
            foreach ($fields as [$p, , $dirty]) {
                $p->setValue($svc, $dirty);
            }
            $svc->reset();
            foreach ($fields as [$p, , $dirty]) {
                if ($p->getValue($svc) === $dirty) {
                    $left[] = $class . '::' . $p->getName();
                }

            }
        }
        $this->assertSame([], $left);
    }

    /** The next request must not run against the instance the last one opened. */
    public function testResetForgetsTheBoundInstance(): void
    {
        self::bootKernel();
        foreach ([\App\Service\Media\RadarrClient::class => 'radarr', \App\Service\Media\SonarrClient::class => 'sonarr'] as $class => $type) {
            $client = self::getContainer()->get($class);
            $client->bindInstance(new \App\Entity\ServiceInstance($type, $type . '-4k', '4K', 'http://x.invalid', 'k'));
            $this->assertSame($type . '-4k', $client->getInstance()?->getSlug());
            $client->reset();
            $this->assertNull((new \ReflectionProperty($class, 'instance'))->getValue($client));
        }
    }
}
