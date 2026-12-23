<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle;

use Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass\SharedMiddlewarePass;
use Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass\TenantDoctrinePass;
use Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass\TenantFilterPass;
use Feroz\MultiTenancyBundle\DependencyInjection\CompilerPass\TenantMessengerPass;
use Feroz\MultiTenancyBundle\DependencyInjection\FerozMultiTenancyExtension;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class FerozMultiTenancyBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new TenantFilterPass());
        $container->addCompilerPass(
            new TenantDoctrinePass(),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            TenantDoctrinePass::PRIORITY,
        );
        $container->addCompilerPass(
            new SharedMiddlewarePass(),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            SharedMiddlewarePass::PRIORITY,
        );
        $container->addCompilerPass(
            new TenantMessengerPass(),
            PassConfig::TYPE_BEFORE_OPTIMIZATION,
            TenantMessengerPass::PRIORITY,
        );
    }

    public function getContainerExtension(): ExtensionInterface
    {
        // Bundle::$extension is ExtensionInterface|false, not |null, so ??=
        // would hand back false once the parent has cached a miss.
        if (!$this->extension instanceof ExtensionInterface) {
            $this->extension = new FerozMultiTenancyExtension();
        }

        return $this->extension;
    }
}
