<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\ORM\Configuration;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Query\Filter\SQLFilter;

/**
 * Builds an ORM Configuration that works across the supported dependency range.
 *
 * ORM 3 grew enableNativeLazyObjects() partway through the 3.x line, and on
 * PHP >= 8.4 the legacy lazy-ghost path it replaces was removed from
 * symfony/var-exporter 8. So the call is required on new ORM + new PHP, and
 * absent on old ORM - guard on the method, not on the PHP version.
 */
final class OrmConfigFactory
{
    /**
     * @param list<string>                     $entityPaths
     * @param class-string<SQLFilter>|null     $filterClass
     */
    public static function create(array $entityPaths, ?string $filterClass = null): Configuration
    {
        $config = ORMSetup::createAttributeMetadataConfiguration($entityPaths, isDevMode: true);

        if (null !== $filterClass) {
            $config->addFilter('tenant', $filterClass);
        }

        // PHPStan sees the method on the installed ORM, but the constraint
        // allows ORM 3.0, which predates it - hence the reflection check rather
        // than a direct call. The CI lowest-dependency lane covers this.
        if (\PHP_VERSION_ID >= 80400 && method_exists(Configuration::class, 'enableNativeLazyObjects')) {
            $config->enableNativeLazyObjects(true);
        }

        return $config;
    }
}
