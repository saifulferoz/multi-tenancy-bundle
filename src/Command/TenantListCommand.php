<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Command;

use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'tenant:list', description: 'Lists the tenants known to the registry.')]
final class TenantListCommand extends Command
{
    public function __construct(
        private readonly TenantRegistryInterface $registry,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $rows = [];

        foreach ($this->registry->all() as $tenant) {
            $rows[] = [
                $tenant->getIdentifier(),
                (string) $tenant->getId(),
                $tenant->isActive() ? 'active' : 'suspended',
            ];
        }

        if ([] === $rows) {
            $io->warning(
                'No tenants found. Configure multi_tenancy.registry.entity, or override the '
                .'TenantRegistryInterface alias.'
            );

            return Command::SUCCESS;
        }

        $io->table(['Identifier', 'ID', 'Status'], $rows);
        $io->writeln(\sprintf('<info>%d tenant(s)</info>', \count($rows)));

        return Command::SUCCESS;
    }
}
