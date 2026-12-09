<?php

declare(strict_types=1);

namespace Webong\ComposerSource\Tests;

use PHPUnit\Framework\TestCase;
use Webong\ComposerSource\SurfaceConfiguration;
use Webong\ComposerSource\SurfaceInspection;

final class SurfaceInspectionTest extends TestCase
{
    public function testAnUnconfiguredUnprunedPackageIsFull(): void
    {
        $inspection = $this->inspection();

        self::assertSame(SurfaceInspection::FULL, $inspection->status());
        self::assertSame([], $inspection->nextSteps());
    }

    public function testSelectingFromAFullPackageOnlyNeedsALockRefresh(): void
    {
        self::assertSame(['composer update --lock'], $this->inspection()->stepsFor(['core'], true));
    }

    public function testWithoutAComposerLockTheStepIsAPlainUpdate(): void
    {
        self::assertSame(['composer update'], $this->inspection(hasLock: false)->stepsFor(['core'], true));
    }

    public function testAConfiguredButUnappliedSelectionIsPending(): void
    {
        $inspection = $this->inspection(configured: ['core', 'lua']);

        self::assertSame(SurfaceInspection::PENDING, $inspection->status());
        self::assertSame(['composer update --lock'], $inspection->nextSteps());
    }

    public function testAnAppliedAndRecordedSelectionIsProjected(): void
    {
        $inspection = $this->inspection(marker: $this->marker(['core']), configured: ['core'], locked: ['core']);

        self::assertSame(SurfaceInspection::PROJECTED, $inspection->status());
        self::assertSame([], $inspection->nextSteps());
    }

    public function testAMissingStateEntryKeepsTheSelectionPending(): void
    {
        $inspection = $this->inspection(marker: $this->marker(['core']), configured: ['core']);

        self::assertSame(SurfaceInspection::PENDING, $inspection->status());
    }

    public function testWideningOverPrunedFilesNeedsAReinstall(): void
    {
        $inspection = $this->inspection(marker: $this->marker(['core'], ['src/Lua/Runtime.php']), configured: ['core'], locked: ['core']);

        self::assertSame(['src/Lua/Runtime.php'], $inspection->filesToRestore(['core', 'lua']));
        self::assertSame(
            ['composer reinstall acme/monolith', 'composer update --lock'],
            $inspection->stepsFor(['core', 'lua'], true),
        );
        self::assertTrue($inspection->toArray()['surfaces'][2]['needs_reinstall']);
    }

    public function testNarrowingNeverNeedsAReinstall(): void
    {
        $inspection = $this->inspection(marker: $this->marker(['core', 'lua'], ['README.md']), configured: ['core', 'lua'], locked: ['core', 'lua']);

        self::assertSame(['composer update --lock'], $inspection->stepsFor(['core'], true));
    }

    public function testAPrunedPackageWithoutConfigurationIsStale(): void
    {
        $inspection = $this->inspection(marker: $this->marker(['core'], ['src/Lua/Runtime.php']));

        self::assertSame(SurfaceInspection::STALE, $inspection->status());
        self::assertSame(['composer reinstall acme/monolith'], $inspection->nextSteps());
    }

    public function testAConfiguredMissingPackageNeedsAnUpdate(): void
    {
        $inspection = new SurfaceInspection('acme/monolith', null, false, configured: ['core']);

        self::assertSame(SurfaceInspection::NOT_INSTALLED, $inspection->status());
        self::assertSame(['composer update acme/monolith'], $inspection->nextSteps());
    }

    public function testAConflictBlocksTheProjection(): void
    {
        $inspection = $this->inspection(configured: ['core'], conflict: 'workspace');

        self::assertSame(SurfaceInspection::BLOCKED, $inspection->status());
        self::assertSame([], $inspection->nextSteps());
    }

    public function testItSuggestsTheClosestSurfaceName(): void
    {
        $inspection = $this->inspection();

        self::assertSame('javascript', $inspection->suggest('javscript'));
        self::assertNull($inspection->suggest('python'));
    }

    /**
     * @param array<string, mixed>|null $marker
     * @param list<string>|null $configured
     * @param list<string>|null $locked
     */
    private function inspection(
        ?array $marker = null,
        ?array $configured = null,
        ?array $locked = null,
        ?string $conflict = null,
        bool $hasLock = true,
    ): SurfaceInspection {
        $surfaces = SurfaceConfiguration::parse([
            'core' => ['src/Core'],
            'javascript' => ['src/JavaScript'],
            'lua' => ['src/Lua'],
        ]);

        return new SurfaceInspection('acme/monolith', '1.0.0', true, $surfaces, $marker, $configured, $locked,
            $conflict, hasLock: $hasLock);
    }

    /**
     * @param list<string> $surfaces
     * @param list<string> $removed
     * @return array<string, mixed>
     */
    private function marker(array $surfaces, array $removed = []): array
    {
        return ['format' => 1, 'package' => 'acme/monolith', 'surfaces' => $surfaces, 'removed' => $removed];
    }
}
