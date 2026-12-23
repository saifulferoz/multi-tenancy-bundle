<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Command;

use Feroz\MultiTenancyBundle\Tenant\Registry\TenantRegistryInterface;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Shared --tenant / --all selection for commands that operate on tenants.
 *
 * There is deliberately no default. A command that silently picks "all tenants"
 * or "the first tenant" when the operator forgot to say is how a migration
 * intended for staging reaches production data.
 */
abstract class TenantAwareCommand extends Command
{
    public function __construct(
        protected readonly TenantRegistryInterface $registry,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'tenant',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Tenant identifier. Repeatable.',
            )
            ->addOption('all', null, InputOption::VALUE_NONE, 'Every active tenant.')
            ->addOption(
                'include-inactive',
                null,
                InputOption::VALUE_NONE,
                'With --all, include suspended tenants.',
            )
        ;
    }

    /**
     * @return list<TenantInterface>
     *
     * @throws \InvalidArgumentException on an unknown tenant or no selection
     */
    protected function selectTenants(InputInterface $input): array
    {
        /** @var list<string> $identifiers */
        $identifiers = $input->getOption('tenant');
        $all = (bool) $input->getOption('all');

        if ($all && [] !== $identifiers) {
            throw new \InvalidArgumentException('Use either --tenant or --all, not both.');
        }

        if ($all) {
            $includeInactive = (bool) $input->getOption('include-inactive');

            $tenants = [];

            foreach ($this->registry->all() as $tenant) {
                if ($includeInactive || $tenant->isActive()) {
                    $tenants[] = $tenant;
                }
            }

            return $tenants;
        }

        if ([] === $identifiers) {
            throw new \InvalidArgumentException(
                'No tenants selected. Pass --tenant=<identifier> (repeatable) or --all.'
            );
        }

        $tenants = [];

        foreach ($identifiers as $identifier) {
            // Unknown identifiers abort before any work starts: a typo must not
            // quietly mean "one fewer tenant migrated".
            $tenants[] = $this->registry->findByIdentifier($identifier)
                ?? throw new \InvalidArgumentException(\sprintf('Unknown tenant "%s".', $identifier));
        }

        return $tenants;
    }
}
