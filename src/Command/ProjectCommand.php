<?php

declare(strict_types=1);

namespace Webong\ComposerSource\Command;

use Composer\Command\BaseCommand;
use Composer\Config\JsonConfigSource;
use Composer\Factory;
use Composer\Json\JsonFile;
use InvalidArgumentException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Webong\ComposerSource\ProjectionConfiguration;
use Webong\ComposerSource\ProjectionDefinition;
use Webong\ComposerSource\SourceLock;
use Webong\ComposerSource\SourcePluginConfig;
use Webong\ComposerSource\SurfaceInspection;
use Webong\ComposerSource\SurfaceInspector;

/**
 * `composer source:project <package> [surface...]` — edit a projection
 * selection in composer.json and say exactly what to run next.
 *
 * Like source:catalog this is an explicit setup command: it is the only place
 * projections are written, and it never runs install, update or reinstall.
 */
final class ProjectCommand extends BaseCommand
{
    public const NAME = 'source:project';

    protected function configure(): void
    {
        $this
            ->setName(self::NAME)
            ->setDescription('Select which surfaces of an installed package to keep.')
            ->addArgument('package', InputArgument::REQUIRED, 'Package to project, such as acme/monolith.')
            ->addArgument('surfaces', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Replace the selection with these surfaces.')
            ->addOption('add', 'a', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Add a surface to the current selection.')
            ->addOption('remove', 'r', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Remove a surface from the current selection.')
            ->addOption('clear', null, InputOption::VALUE_NONE, 'Remove the projection and go back to the full package.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the change without writing composer.json.')
            ->setHelp(<<<'HELP'
Examples:

  <info>composer source:project acme/monolith core javascript</info>   set the selection
  <info>composer source:project acme/monolith --add lua</info>        widen
  <info>composer source:project acme/monolith --remove javascript</info>   narrow
  <info>composer source:project acme/monolith --clear</info>          keep the full package
  <info>composer source:project acme/monolith</info>                  choose interactively

Surface names are checked against the installed package. The command only
edits extra.source-plugin.projections; it then prints the Composer command
that applies the change (composer update --lock, or composer reinstall when
previously pruned files are needed back).
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $composer = $this->requireComposer();
        $package = strtolower(trim((string) $input->getArgument('package')));
        if (preg_match(ProjectionDefinition::PACKAGE_PATTERN, $package) !== 1) {
            throw new InvalidArgumentException('Use a package name such as acme/monolith.');
        }

        $inspector = new SurfaceInspector($composer);
        $inspection = $inspector->inspect($package);
        if ($inspection->conflict !== null) {
            throw new InvalidArgumentException($inspection->conflict);
        }
        if ($inspector->workspaceError() !== null) {
            throw new InvalidArgumentException($inspector->workspaceError());
        }

        /** @var list<string> $set */
        $set = $this->names($input->getArgument('surfaces'));
        $add = $this->names($input->getOption('add'));
        $remove = $this->names($input->getOption('remove'));
        $clear = (bool) $input->getOption('clear');

        if ($clear && ($set !== [] || $add !== [] || $remove !== [])) {
            throw new InvalidArgumentException('--clear cannot be combined with surfaces, --add or --remove.');
        }
        if ($set !== [] && ($add !== [] || $remove !== [])) {
            throw new InvalidArgumentException('Either list the complete selection or use --add/--remove, not both.');
        }

        if (! $clear && $set === [] && $add === [] && $remove === []) {
            $chosen = $this->choose($input, $inspection);
            if ($chosen === null) {
                SurfaceReport::detail($output, $inspection);
                $output->writeln('');
                $output->writeln(sprintf('Select with: <comment>composer source:project %s surface...</comment>', $package));

                return 0;
            }
            $set = $chosen;
        }

        $current = $inspection->configured;
        $selection = $clear ? null : $this->resolve($inspection, $current ?? [], $set, $add, $remove, $output);

        if ($selection === $current) {
            $output->writeln(sprintf('<info>%s</info> is already %s.', $package, $selection === null
                ? 'unprojected'
                : 'projected to ['.implode(', ', $selection).']'));
            SurfaceReport::next($output, $inspection->stepsFor($selection));

            return 0;
        }

        $output->writeln(sprintf(
            '%s %s: [%s] -> [%s]',
            $input->getOption('dry-run') ? 'Would change' : 'Changing',
            $package,
            $current === null ? 'full package' : implode(', ', $current),
            $selection === null ? 'full package' : implode(', ', $selection),
        ));

        $projections = $this->rawProjections();
        $projections = array_filter(
            $projections,
            static fn (mixed $key): bool => strtolower(trim((string) $key)) !== $package,
            ARRAY_FILTER_USE_KEY,
        );
        if ($selection !== null) {
            $projections[$package] = ['surfaces' => $selection];
            ksort($projections);
        }

        // Validate the whole result the same way plugin activation will.
        ProjectionConfiguration::parse(
            $projections,
            SourcePluginConfig::mirrors($composer),
            SourcePluginConfig::loaders($composer),
        );

        if (! $input->getOption('dry-run')) {
            $this->write($projections);
            if ($selection === null) {
                $this->forgetState($package);
            }
            $output->writeln('<info>Updated composer.json.</info>');
        }

        SurfaceReport::next($output, $inspection->stepsFor($selection, true));

        return 0;
    }

    /**
     * @param list<string> $current
     * @param list<string> $set
     * @param list<string> $add
     * @param list<string> $remove
     * @return list<string>
     */
    private function resolve(
        SurfaceInspection $inspection,
        array $current,
        array $set,
        array $add,
        array $remove,
        OutputInterface $output,
    ): array {
        $known = $inspection->surfaces !== [];
        if (! $known) {
            if ($inspection->installed) {
                throw new InvalidArgumentException(sprintf('[%s]: %s', $inspection->package, $inspection->error ?? 'it declares no surfaces.'));
            }
            $output->writeln(sprintf(
                '<warning>%s is not installed, so surface names cannot be checked yet.</warning>',
                $inspection->package,
            ));
        }

        foreach ([...$set, ...$add] as $name) {
            if ($known && ! isset($inspection->surfaces[$name])) {
                $suggestion = $inspection->suggest($name);
                throw new InvalidArgumentException(sprintf(
                    '%s has no surface [%s].%s Available: %s.',
                    $inspection->package,
                    $name,
                    $suggestion === null ? '' : ' Did you mean ['.$suggestion.']?',
                    implode(', ', array_keys($inspection->surfaces)),
                ));
            }
        }
        foreach ($remove as $name) {
            if (! in_array($name, $current, true)) {
                $output->writeln(sprintf('<warning>[%s] is not selected; nothing to remove.</warning>', $name));
            }
        }

        $selection = $set !== [] ? $set : array_values(array_diff(array_merge($current, $add), $remove));
        $selection = array_values(array_unique($selection));
        sort($selection);
        if ($selection === []) {
            throw new InvalidArgumentException(sprintf(
                'A projection must keep at least one surface. Use --clear to keep the full %s package instead.',
                $inspection->package,
            ));
        }

        return $selection;
    }

    /** @return list<string>|null */
    private function choose(InputInterface $input, SurfaceInspection $inspection): ?array
    {
        if (! $input->isInteractive() || $inspection->surfaces === []) {
            return null;
        }

        $choices = array_map('strval', array_keys($inspection->surfaces));
        $defaults = [];
        foreach ($choices as $index => $name) {
            if (in_array($name, $inspection->configured ?? [], true)) {
                $defaults[] = (string) $index;
            }
        }

        $picked = $this->getIO()->select(
            sprintf('Surfaces of %s to keep (comma-separated)', $inspection->package),
            $choices,
            $defaults === [] ? false : implode(',', $defaults),
            false,
            'Value "%s" is invalid',
            true,
        );

        $selection = [];
        foreach ((array) $picked as $index) {
            $selection[] = $choices[(int) $index];
        }

        return $selection;
    }

    /** @return list<string> */
    private function names(mixed $values): array
    {
        $names = [];
        foreach ((array) $values as $value) {
            // Accept "core,javascript" as well as separate arguments.
            foreach (explode(',', (string) $value) as $name) {
                if (trim($name) !== '') {
                    $names[] = trim($name);
                }
            }
        }

        return $names;
    }

    /** @return array<string, mixed> projections exactly as composer.json has them */
    private function rawProjections(): array
    {
        $manifest = (new JsonFile(Factory::getComposerFile()))->read();
        $projections = $manifest['extra'][SourcePluginConfig::EXTRA_KEY]['projections'] ?? [];

        return is_array($projections) ? $projections : [];
    }

    /** @param array<string, mixed> $projections */
    private function write(array $projections): void
    {
        $source = new JsonConfigSource(new JsonFile(Factory::getComposerFile()));
        $key = 'extra.'.SourcePluginConfig::EXTRA_KEY.'.projections';
        if ($projections === []) {
            $source->removeProperty($key);
        } else {
            $source->addProperty($key, $projections);
        }
    }

    /** Drop committed state for a projection that no longer exists. */
    private function forgetState(string $package): void
    {
        $file = SourceLock::path();
        if (! is_file($file)) {
            return;
        }
        $lock = SourceLock::read($file);
        if (! isset($lock['projections'][$package])) {
            return;
        }
        unset($lock['projections'][$package]);
        SourceLock::write($file, $lock);
    }
}
