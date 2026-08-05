<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security\Api;

use Feroz\MultiTenancyBundle\Security\TenantBoundTokenInterface;
use Feroz\MultiTenancyBundle\Security\TenantTokenAttributes;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Default extractor: reads the claim from a tenant-bound token, or from a token
 * attribute for authenticators that cannot control their token class.
 *
 * AccessTokenHandlerInterface::getUserBadgeFrom() receives only the raw token
 * string - no Request, no host - so the handler cannot compare the token's
 * tenant against the URL's. It can only put the claim somewhere the listener
 * can find it, which is what this reads.
 */
final class TenantClaimExtractor implements TenantClaimExtractorInterface
{
    public function extract(TokenInterface $token): string|int|null
    {
        if ($token instanceof TenantBoundTokenInterface) {
            return $token->getTenantId();
        }

        if (!$token->hasAttribute(TenantTokenAttributes::TENANT_ID)) {
            return null;
        }

        $claim = $token->getAttribute(TenantTokenAttributes::TENANT_ID);

        return \is_string($claim) || \is_int($claim) ? $claim : null;
    }
}
