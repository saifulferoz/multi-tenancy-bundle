<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Doctrine;

use Feroz\MultiTenancyBundle\Doctrine\Filter\TenantFilter;

/**
 * Installs the metadata registry on the filter class before anything queries.
 *
 * Doctrine instantiates SQLFilter itself, and FilterCollection::disable()
 * discards the instance, so the registry cannot be constructor-injected and
 * cannot be set once on a single instance either. It is held statically and
 * installed here at the start of every request and console command.
 */
final class TenantFilterInitializer
{
    public function __construct(private readonly TenantMetadataRegistry $registry)
    {
        // Installed here as well as on the events below, because plenty of code
        // reaches the EntityManager without either firing: functional tests,
        // data fixtures, Messenger workers between messages. Those all hit an
        // unconfigured filter, which fails closed - correct, but useless if
        // there was never an opportunity to configure it.
        $this->install();
    }

    public function onKernelRequest(): void
    {
        $this->install();
    }

    public function onConsoleCommand(): void
    {
        $this->install();
    }

    public function install(): void
    {
        TenantFilter::setMetadataRegistry($this->registry);
    }
}
