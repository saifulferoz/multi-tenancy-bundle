<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Command;

use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs another console command once per tenant.
 *
 * Generic on purpose. Migrations are the obvious case, but so are cache
 * warmers, fixtures and one-off backfills - and keeping this generic avoids a
 * hard dependency on doctrine/migrations for applications using the
 * discriminator strategy, which do not need it.
 *
 *   bin/console tenant:each --all -- doctrine:migrations:migrate --no-interaction
 */
#[AsCommand(
    name: 'tenant:each',
    description: 'Runs a console command once for each selected tenant.',
)]
final class TenantEachCommand extends TenantAwareCommand
{
    public function __construct(
        TenantRegistryInterface $registry,
        private readonly TenantRunner $runner,
    ) {
        parent::__construct($registry);
    }

    protected function configure(): void
    {
        parent::configure();

        $this
            ->addArgument(
                'command_line',
                InputArgument::REQUIRED,
                'The command to run, e.g. "doctrine:migrations:migrate --no-interaction".',
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Show which tenants would be affected without running anything.',
            )
            ->addOption(
                'stop-on-failure',
                null,
                InputOption::VALUE_NONE,
                'Abort after the first failing tenant instead of continuing.',
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $tenants = $this->selectTenants($input);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        if ([] === $tenants) {
            $io->warning('No tenants matched the selection.');

            return Command::SUCCESS;
        }

        /** @var string $commandLine */
        $commandLine = $input->getArgument('command_line');

        if ((bool) $input->getOption('dry-run')) {
            $io->section(\sprintf('Would run "%s" for:', $commandLine));
            $io->listing(array_map(static fn ($t): string => $t->getIdentifier(), $tenants));

            return Command::SUCCESS;
        }

        $application = $this->getApplication()
            ?? throw new \LogicException('tenant:each must be registered with an Application.');

        $stopOnFailure = (bool) $input->getOption('stop-on-failure');
        $failFast = false;

        $results = $this->runner->run($tenants, function ($tenant) use (
            $application,
            $commandLine,
            $output,
            $io,
            $stopOnFailure,
            &$failFast,
        ): void {
            if ($failFast) {
                throw new \RuntimeException('Skipped: an earlier tenant failed.');
            }

            $io->writeln(\sprintf('<comment>[%s]</comment>', $tenant->getIdentifier()));

            // Buffer per tenant so one command's output cannot be mistaken for
            // another's when several run in sequence.
            $buffer = new BufferedOutput($output->getVerbosity(), $output->isDecorated());
            $exitCode = $application->run($this->buildInput($commandLine), $buffer);

            $output->write($buffer->fetch());

            if (Command::SUCCESS !== $exitCode) {
                if ($stopOnFailure) {
                    $failFast = true;
                }

                throw new \RuntimeException(\sprintf('Command exited with code %d.', $exitCode));
            }
        });

        return $this->report($io, $results, $commandLine);
    }

    private function buildInput(string $commandLine): InputInterface
    {
        $input = new StringInput($commandLine);
        // Sub-commands must never block on a prompt: a fan-out over hundreds of
        // tenants has no operator watching each one.
        $input->setInteractive(false);

        return $input;
    }

    /**
     * @param list<TenantRunResult> $results
     */
    private function report(SymfonyStyle $io, array $results, string $commandLine): int
    {
        $failures = TenantRunner::failures($results);

        $io->newLine();
        $io->table(
            ['Tenant', 'Result', 'Duration'],
            array_map(static fn (TenantRunResult $r): array => [
                $r->tenant->getIdentifier(),
                $r->successful ? '<info>ok</info>' : '<error>failed</error>',
                \sprintf('%.2fs', $r->durationSeconds),
            ], $results),
        );

        if ([] === $failures) {
            $io->success(\sprintf('"%s" succeeded for %d tenant(s).', $commandLine, \count($results)));

            return Command::SUCCESS;
        }

        foreach ($failures as $failure) {
            $io->writeln(\sprintf(
                '  <error>%s</error>: %s',
                $failure->tenant->getIdentifier(),
                $failure->error?->getMessage() ?? 'unknown error',
            ));
        }

        $io->error(\sprintf(
            '%d of %d tenant(s) failed. The others completed; re-run for the failures with --tenant.',
            \count($failures),
            \count($results),
        ));

        return Command::FAILURE;
    }
}
