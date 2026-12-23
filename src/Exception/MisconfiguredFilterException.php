<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

/**
 * The tenant filter could not build a constraint it was required to build.
 *
 * Always fatal: the alternative is an unfiltered query returning every
 * tenant's rows.
 */
final class MisconfiguredFilterException extends \LogicException implements MultiTenancyExceptionInterface
{
    public static function missingMetadataRegistry(string $filterClass): self
    {
        return new self(\sprintf(
            '%s has no metadata registry. It must be configured once at boot via '
            .'%s::setMetadataRegistry(); without it the filter cannot tell tenant-aware '
            .'entities from shared ones and would emit unfiltered queries.',
            $filterClass,
            $filterClass,
        ));
    }

    public static function missingTenantField(string $className, string $field): self
    {
        return new self(\sprintf(
            'Entity "%s" is #[TenantAware] but has no mapped field "%s". Add the field, or point '
            .'the attribute at the correct one with #[TenantAware(field: ...)].',
            $className,
            $field,
        ));
    }
}
