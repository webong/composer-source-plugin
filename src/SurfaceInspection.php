<?php

declare(strict_types=1);

namespace Webong\ComposerSource;

/**
 * What one package offers and how its projection currently stands: declared
 * surfaces, the consumer's selection, the installed tree and the committed
 * state. Read-only; it never changes files.
 */
final class SurfaceInspection
{
    public const FULL = 'full';
    public const PROJECTED = 'projected';
    public const PENDING = 'pending';
    public const STALE = 'stale';
    public const NOT_INSTALLED = 'not-installed';
    public const BLOCKED = 'blocked';
    public const INVALID = 'invalid';

    /**
     * @param array<string, SurfaceDefinition> $surfaces
     * @param array<string, mixed>|null $marker
     * @param list<string>|null $configured surfaces selected in composer.json
     * @param list<string>|null $locked surfaces recorded in composer-source.lock
     */
    public function __construct(
        public readonly string $package,
        public readonly ?string $version,
        public readonly bool $installed,
        public readonly array $surfaces = [],
        public readonly ?array $marker = null,
        public readonly ?array $configured = null,
        public readonly ?array $locked = null,
        public readonly ?string $conflict = null,
        public readonly ?string $error = null,
        public readonly bool $lockFresh = true,
        public readonly bool $hasLock = true,
    ) {
    }

    /** @return list<string>|null surfaces the installed tree is pruned to */
    public function applied(): ?array
    {
        $surfaces = $this->marker['surfaces'] ?? null;

        return is_array($surfaces) ? array_values($surfaces) : null;
    }

    public function status(): string
    {
        if ($this->error !== null) {
            return self::INVALID;
        }
        if ($this->conflict !== null) {
            return self::BLOCKED;
        }
        if (! $this->installed) {
            return $this->configured === null ? self::FULL : self::NOT_INSTALLED;
        }
        if ($this->configured === null) {
            return $this->marker === null ? self::FULL : self::STALE;
        }

        return $this->applied() === $this->configured && $this->locked === $this->configured
            ? self::PROJECTED
            : self::PENDING;
    }

    /**
     * Files a selection needs that an earlier projection already deleted.
     *
     * @param list<string> $selection
     * @return list<string>
     */
    public function filesToRestore(array $selection): array
    {
        return ProjectionPlanner::filesToRestore($this->surfaces, $selection, $this->marker);
    }

    /**
     * The commands that bring the installed tree and committed state in line
     * with a selection. A null selection means the full, unprojected package.
     *
     * @param list<string>|null $selection
     * @param bool $manifestChanged composer.json was (or is about to be) edited
     * @return list<string>
     */
    public function stepsFor(?array $selection, bool $manifestChanged = false): array
    {
        if ($this->error !== null || $this->conflict !== null) {
            return [];
        }
        if (! $this->installed) {
            return $selection === null ? [] : ['composer update '.$this->package];
        }

        $reinstall = $selection === null
            ? $this->marker !== null
            : $this->filesToRestore($selection) !== [];

        // A reinstall projects the fresh archive and records state itself.
        // Otherwise an update must project and record the new selection.
        $unrecorded = $selection !== null && ! $reinstall
            && ($this->applied() !== $selection || $this->locked !== $selection);

        $steps = $reinstall ? ['composer reinstall '.$this->package] : [];
        if ($unrecorded || $manifestChanged || ! $this->lockFresh) {
            // --lock refreshes the content hash (extra is part of it) without
            // upgrading anything, and as an update it may record state.
            $steps[] = $this->hasLock ? 'composer update --lock' : 'composer update';
        }

        return $steps;
    }

    /** @return list<string> */
    public function nextSteps(): array
    {
        return match ($this->status()) {
            self::PENDING, self::NOT_INSTALLED, self::STALE => $this->stepsFor($this->configured),
            default => [],
        };
    }

    /** Closest declared surface name for a typo, if one is reasonably close. */
    public function suggest(string $name): ?string
    {
        $best = null;
        $distance = PHP_INT_MAX;
        foreach (array_keys($this->surfaces) as $candidate) {
            $candidate = (string) $candidate;
            $score = levenshtein(strtolower($name), strtolower($candidate));
            if ($score < $distance) {
                [$best, $distance] = [$candidate, $score];
            }
        }

        return $best !== null && $distance <= max(2, intdiv(strlen($name), 3)) ? $best : null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $configured = $this->configured ?? [];
        $surfaces = [];
        foreach ($this->surfaces as $name => $definition) {
            $surfaces[] = [
                'name' => $name,
                'include' => $definition->include,
                'exclude' => $definition->exclude,
                'selected' => in_array($name, $configured, true),
                'needs_reinstall' => ! in_array($name, $configured, true)
                    && $this->filesToRestore([...$configured, $name]) !== [],
            ];
        }

        return [
            'package' => $this->package,
            'version' => $this->version,
            'status' => $this->status(),
            'selected' => $this->configured,
            'applied' => $this->applied(),
            'locked' => $this->locked,
            'surfaces' => $surfaces,
            'next' => $this->nextSteps(),
            'problem' => $this->error ?? $this->conflict,
        ];
    }
}
