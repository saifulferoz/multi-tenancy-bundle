<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional\App;

use Composer\InstalledVersions;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Feroz\MultiTenancyBundle\FerozMultiTenancyBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Boots the bundle the way an application does. Hand-built object graphs cannot
 * catch wiring faults, which is where isolation silently fails to apply.
 */
final class TestKernel extends Kernel implements CompilerPassInterface
{
    /**
     * @param array<string, mixed> $tenancy   the multi_tenancy configuration
     * @param array<string, mixed> $doctrine  the doctrine configuration
     * @param array<string, mixed> $framework extra framework configuration
     */
    public function __construct(
        private readonly string $dir,
        private readonly array $tenancy,
        private readonly array $doctrine,
        private readonly array $framework = [],
    ) {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new FerozMultiTenancyBundle();
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', [
                'secret' => 'test',
                'http_method_override' => false,
                'handle_all_throwables' => true,
                'php_errors' => ['log' => false],
                ...$this->framework,
            ]);
            $container->loadFromExtension('doctrine', $this->doctrine);
            $container->loadFromExtension('multi_tenancy', $this->tenancy);

            $container->register('logger', \Psr\Log\NullLogger::class);
            $container->register(CreateInvoiceHandler::class)
                ->setArguments([new Reference('doctrine.orm.entity_manager')])
                ->addTag('messenger.message_handler', ['handles' => CreateInvoice::class]);
        });
    }

    /**
     * Lets tests read the services as wired, without changing the wiring.
     */
    public function process(ContainerBuilder $container): void
    {
        foreach ([...$container->getDefinitions(), ...$container->getAliases()] as $id => $service) {
            if (1 === preg_match('/^(Feroz|doctrine\.|cache\.app|cache\.tagged|(messenger\.bus\.default|messenger\.transport\.async|command\.bus|event\.bus|services_resetter)$)/', (string) $id)
                && ($service instanceof Alias || !$service->isAbstract())
            ) {
                $service->setPublic(true);
            }
        }
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }

    public function getCacheDir(): string
    {
        return $this->dir.'/cache';
    }

    public function getLogDir(): string
    {
        return $this->dir.'/log';
    }

    /**
     * @param array<string, mixed> $orm
     *
     * @return array<string, mixed>
     */
    public static function orm(array $orm): array
    {
        // DoctrineBundle 3 always uses native lazy objects; 2.x needs telling.
        if (version_compare((string) InstalledVersions::getVersion('doctrine/doctrine-bundle'), '3.0', '<')) {
            $orm['auto_generate_proxy_classes'] = true;

            if (\PHP_VERSION_ID >= 80400) {
                $orm['enable_native_lazy_objects'] = true;
            } else {
                $orm['enable_lazy_ghost_objects'] = true;
            }
        }

        return $orm;
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass($this, PassConfig::TYPE_BEFORE_REMOVING);
    }
}
