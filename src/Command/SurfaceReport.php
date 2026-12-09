<?php

declare(strict_types=1);

namespace Webong\ComposerSource\Command;

use Symfony\Component\Console\Output\OutputInterface;
use Webong\ComposerSource\SurfaceInspection;

/** Human-readable rendering shared by source:surfaces and source:project. */
final class SurfaceReport
{
    /** @param array<string, SurfaceInspection> $inspections */
    public static function overview(OutputInterface $output, array $inspections): void
    {
        if ($inspections === []) {
            $output->writeln('No installed package declares surfaces, and no projections are configured.');

            return;
        }

        $width = max(array_map('strlen', array_keys($inspections)));
        $output->writeln(sprintf('<info>%d package(s) with surfaces:</info>', count($inspections)));
        foreach ($inspections as $inspection) {
            $selected = $inspection->configured ?? [];
            $names = [];
            foreach (array_keys($inspection->surfaces) as $name) {
                $names[] = in_array($name, $selected, true) ? '<info>'.$name.'</info>*' : (string) $name;
            }
            $output->writeln(sprintf(
                '  %s %s %s %s',
                str_pad($inspection->package, $width),
                str_pad($inspection->version ?? '-', 10),
                self::status($inspection, 22),
                implode(', ', $names),
            ));
        }

        $output->writeln('');
        $output->writeln('* selected. Details: <comment>composer source:surfaces vendor/package</comment>');
        $output->writeln('Change a selection: <comment>composer source:project vendor/package surface...</comment>');
        self::steps($output, $inspections);
    }

    public static function detail(OutputInterface $output, SurfaceInspection $inspection): void
    {
        $output->writeln(sprintf(
            '<info>%s</info> %s  %s',
            $inspection->package,
            $inspection->version ?? '',
            self::status($inspection),
        ));

        $problem = $inspection->error ?? $inspection->conflict;
        if ($problem !== null) {
            $output->writeln('<error>'.$problem.'</error>');
        }

        $applied = $inspection->applied();
        if ($applied !== null && $applied !== $inspection->configured) {
            $output->writeln('  installed tree is pruned to ['.implode(', ', $applied).']');
        }

        if ($inspection->surfaces === [] && $inspection->installed && $problem === null) {
            $output->writeln('  declares no surfaces');
        }
        if (! $inspection->installed) {
            $output->writeln('  not installed; surfaces are listed once Composer installs it');
        }

        $selected = $inspection->configured ?? [];
        $width = $inspection->surfaces === [] ? 0 : max(array_map('strlen', array_map('strval', array_keys($inspection->surfaces))));
        foreach ($inspection->surfaces as $name => $definition) {
            $isSelected = in_array($name, $selected, true);
            $patterns = $definition->include;
            foreach ($definition->exclude as $exclude) {
                $patterns[] = '!'.$exclude;
            }
            $note = '';
            if (! $isSelected && $inspection->filesToRestore([...$selected, (string) $name]) !== []) {
                $note = '  <comment>(adding needs a reinstall)</comment>';
            }
            $output->writeln(sprintf(
                '  %s %s  %s%s',
                $isSelected ? '<info>[x]</info>' : '[ ]',
                str_pad((string) $name, $width),
                implode(', ', $patterns),
                $note,
            ));
        }

        self::steps($output, [$inspection]);
    }

    /** @param list<string> $steps */
    public static function next(OutputInterface $output, array $steps): void
    {
        if ($steps === []) {
            return;
        }
        $output->writeln('Next: <comment>'.implode('</comment> then <comment>', $steps).'</comment>');
    }

    public static function status(SurfaceInspection $inspection, int $pad = 0): string
    {
        [$label, $style] = match ($inspection->status()) {
            SurfaceInspection::PROJECTED => ['projected', 'info'],
            SurfaceInspection::PENDING => ['pending', 'comment'],
            SurfaceInspection::STALE => ['pruned, not configured', 'comment'],
            SurfaceInspection::NOT_INSTALLED => ['not installed', 'comment'],
            SurfaceInspection::BLOCKED => ['cannot project', null],
            SurfaceInspection::INVALID => ['invalid', 'error'],
            default => ['full package', null],
        };
        $label = str_pad($label, $pad);

        return $style === null ? $label : '<'.$style.'>'.$label.'</'.$style.'>';
    }

    /** @param array<string, SurfaceInspection>|list<SurfaceInspection> $inspections */
    private static function steps(OutputInterface $output, array $inspections): void
    {
        $steps = [];
        foreach ($inspections as $inspection) {
            foreach ($inspection->nextSteps() as $step) {
                $steps[$step] = true;
            }
        }
        if ($steps === []) {
            return;
        }
        // Reinstalls first, then the single lock refresh.
        $steps = array_keys($steps);
        usort($steps, static fn (string $a, string $b): int => [str_contains($a, '--lock') || $a === 'composer update', $a] <=> [str_contains($b, '--lock') || $b === 'composer update', $b]);
        $output->writeln('');
        self::next($output, $steps);
    }
}
