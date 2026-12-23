<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Command;

use Feroz\MultiTenancyBundle\Doctrine\Audit\AuditFinding;
use Feroz\MultiTenancyBundle\Doctrine\Audit\AuditSeverity;
use Feroz\MultiTenancyBundle\Doctrine\Audit\TenantSchemaAuditor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'tenant:schema:audit',
    description: 'Reports schema-level tenancy problems the runtime filter cannot catch.',
)]
final class TenantSchemaAuditCommand extends Command
{
    public function __construct(
        private readonly TenantSchemaAuditor $auditor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'strict',
            null,
            InputOption::VALUE_NONE,
            'Exit non-zero on warnings as well as errors.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $findings = $this->auditor->audit();

        if ([] === $findings) {
            $io->success('No tenancy problems found in the mapping.');

            return Command::SUCCESS;
        }

        $errors = array_values(array_filter(
            $findings,
            static fn (AuditFinding $f): bool => AuditSeverity::Error === $f->severity,
        ));
        $warnings = array_values(array_filter(
            $findings,
            static fn (AuditFinding $f): bool => AuditSeverity::Warning === $f->severity,
        ));

        $this->render($io, 'Errors', $errors);
        $this->render($io, 'Warnings', $warnings);

        $io->writeln(\sprintf(
            '<comment>%d error(s), %d warning(s)</comment>',
            \count($errors),
            \count($warnings),
        ));

        if ([] !== $errors) {
            return Command::FAILURE;
        }

        return (bool) $input->getOption('strict') && [] !== $warnings
            ? Command::FAILURE
            : Command::SUCCESS;
    }

    /**
     * @param list<AuditFinding> $findings
     */
    private function render(SymfonyStyle $io, string $heading, array $findings): void
    {
        if ([] === $findings) {
            return;
        }

        $io->section($heading);

        foreach ($findings as $finding) {
            $io->writeln(\sprintf('<info>%s</info>', $finding->entityClass));
            $io->writeln(\sprintf('  %s', $finding->summary));
            $io->writeln(\sprintf('  <comment>%s</comment>', $finding->detail));
            $io->newLine();
        }
    }
}
