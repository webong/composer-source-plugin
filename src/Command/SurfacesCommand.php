<?php

declare(strict_types=1);

namespace Webong\ComposerSource\Command;

use Composer\Command\BaseCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Webong\ComposerSource\SurfaceInspection;
use Webong\ComposerSource\SurfaceInspector;

/**
 * `composer source:surfaces [package]` — list what installed packages offer
 * and where each projection stands. Read-only.
 */
final class SurfacesCommand extends BaseCommand
{
    public const NAME = 'source:surfaces';

    protected function configure(): void
    {
        $this
            ->setName(self::NAME)
            ->setDescription('List the surfaces installed packages declare and the state of each projection.')
            ->addArgument('package', InputArgument::OPTIONAL, 'Show one package in detail.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output machine-readable JSON.')
            ->setHelp(<<<'HELP'
Without a package, lists every installed package that declares surfaces and
every configured projection. With a package, shows each surface's patterns,
which are selected, and which would need a reinstall to add.

Exits non-zero when a projection is pending, invalid or cannot be applied, so
CI can catch a selection that was edited but never applied.
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $inspector = new SurfaceInspector($this->requireComposer());
        $package = $input->getArgument('package');
        $inspections = is_string($package) && $package !== ''
            ? [$inspector->inspect($package)]
            : $inspector->all();

        if ($input->getOption('json')) {
            $output->writeln((string) json_encode(
                ['packages' => array_values(array_map(static fn (SurfaceInspection $i): array => $i->toArray(), $inspections))],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));
        } elseif (is_string($package) && $package !== '') {
            SurfaceReport::detail($output, $inspections[0]);
        } else {
            SurfaceReport::overview($output, $inspections);
        }

        return self::exitCode($inspections, is_string($package) && $package !== '');
    }

    /** @param array<array-key, SurfaceInspection> $inspections */
    private static function exitCode(array $inspections, bool $explicit): int
    {
        foreach ($inspections as $inspection) {
            $status = $inspection->status();
            // Unselected packages only fail when asked about by name.
            $relevant = $explicit || $inspection->configured !== null;
            if (in_array($status, [SurfaceInspection::PENDING, SurfaceInspection::STALE, SurfaceInspection::NOT_INSTALLED], true)
                || $relevant && in_array($status, [SurfaceInspection::INVALID, SurfaceInspection::BLOCKED], true)
                || $explicit && ! $inspection->installed) {
                return 1;
            }
        }

        return 0;
    }
}
