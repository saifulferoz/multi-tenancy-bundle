<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Cache;

use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * TenantAwareAdapter for pools that support tags.
 *
 * Tags are shared by all tenants, unlike keys: invalidating one drops matching
 * entries everywhere. That costs a recalculation and never exposes a value. Put
 * the tenant id in the tag name to limit it.
 */
final class TenantAwareTagAwareAdapter extends TenantAwareAdapter implements TagAwareAdapterInterface, TagAwareCacheInterface
{
    public function __construct(
        private readonly TagAwareAdapterInterface&TagAwareCacheInterface $tagAware,
        TenantAwareCacheKeyGenerator $keys,
    ) {
        parent::__construct($tagAware, $keys);
    }

    public function invalidateTags(array $tags): bool
    {
        return $this->tagAware->invalidateTags($tags);
    }
}
