<?php

declare(strict_types=1);

namespace Webong\ComposerSource;

use Composer\Composer;
use Composer\Package\PackageInterface;
use Throwable;

/** Builds SurfaceInspection values from the installed tree. Never writes. */
final class SurfaceInspector
{
    /** @var array<string, PackageInterface>|null */
    private ?array $installed = null;

    private ?string $workspaceError = null;

    public function __construct(private readonly Composer $composer)
    {
    }

    /**
     * Every installed package that declares surfaces, plus every configured
     * projection, keyed and sorted by package name.
     *
     * @return array<string, SurfaceInspection>
     */
    public function all(): array
    {
        $names = array_keys($this->configured());
        foreach ($this->installedPackages() as $name => $package) {
            $extra = $package->getExtra();
            $surfaces = $extra[SourcePluginConfig::EXTRA_KEY]['surfaces'] ?? null;
            if (is_array($surfaces) && $surfaces !== []) {
                $names[] = $name;
            }
        }

        $inspections = [];
        foreach (array_unique($names) as $name) {
            $inspections[$name] = $this->inspect($name);
        }
        ksort($inspections);

        return $inspections;
    }

    public function inspect(string $package): SurfaceInspection
    {
        $name = strtolower(trim($package));
        $configured = $this->configured()[$name] ?? null;
        $locked = $this->lockedSurfaces($name);
        $installed = $this->installedPackages()[$name] ?? null;
        $conflict = $this->conflict($name);
        $locker = $this->composer->getLocker();
        $hasLock = $locker->isLocked();
        $lockFresh = ! $hasLock || $locker->isFresh();

        if (! $installed instanceof PackageInterface) {
            return new SurfaceInspection($name, null, false, configured: $configured, locked: $locked,
                conflict: $conflict, lockFresh: $lockFresh, hasLock: $hasLock);
        }

        $surfaces = [];
        $marker = null;
        $error = null;
        try {
            $path = $this->composer->getInstallationManager()->getInstallPath($installed);
            if (! is_string($path) || ! is_dir($path)) {
                throw new \RuntimeException('The installed package path is missing.');
            }
            $surfaces = SurfaceConfiguration::fromPackageRoot($path);
            $marker = ProjectionMarker::read($path);
            if ($surfaces === []) {
                $error = 'Package does not declare any surfaces under extra.source-plugin.surfaces and cannot be projected.';
            }
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }

        return new SurfaceInspection(
            $name,
            $installed->getPrettyVersion(),
            true,
            $surfaces,
            $marker,
            $configured,
            $locked,
            $conflict,
            $error,
            $lockFresh,
            $hasLock,
        );
    }

    /** Why projections cannot be configured or validated at all, if anything. */
    public function workspaceError(): ?string
    {
        $this->loaders();

        return $this->workspaceError;
    }

    /** @return array<string, list<string>> */
    private function configured(): array
    {
        $configured = [];
        foreach (SourcePluginConfig::projections($this->composer) as $package => $configuration) {
            $surfaces = is_array($configuration) ? ($configuration['surfaces'] ?? null) : null;
            if (! is_string($package) || ! is_array($surfaces)) {
                continue;
            }
            $names = array_values(array_unique(array_filter(
                array_map(static fn (mixed $surface): string => is_string($surface) ? trim($surface) : '', $surfaces),
                static fn (string $surface): bool => $surface !== '',
            )));
            sort($names);
            $configured[strtolower(trim($package))] = $names;
        }

        return $configured;
    }

    /** @return list<string>|null */
    private function lockedSurfaces(string $package): ?array
    {
        try {
            $lock = SourceLock::read(SourceLock::path());
        } catch (Throwable) {
            return null;
        }
        $surfaces = $lock['projections'][$package]['surfaces'] ?? null;

        return is_array($surfaces) ? array_values($surfaces) : null;
    }

    private function conflict(string $package): ?string
    {
        return ProjectionConfiguration::conflict(
            $package,
            SourcePluginConfig::mirrors($this->composer),
            $this->loaders(),
        );
    }

    /** @return array<string, mixed> explicit loaders plus implicit workspace loaders */
    private function loaders(): array
    {
        $loaders = SourcePluginConfig::loaders($this->composer);
        try {
            $loaders += WorkspaceConfiguration::loaderConfiguration(WorkspaceConfiguration::discover($this->composer));
        } catch (Throwable $exception) {
            $this->workspaceError = $exception->getMessage();
        }

        return $loaders;
    }

    /** @return array<string, PackageInterface> */
    private function installedPackages(): array
    {
        if ($this->installed === null) {
            $this->installed = [];
            $repository = $this->composer->getRepositoryManager()->getLocalRepository();
            foreach ($repository->getCanonicalPackages() as $package) {
                $this->installed[strtolower($package->getName())] = $package;
            }
        }

        return $this->installed;
    }
}
