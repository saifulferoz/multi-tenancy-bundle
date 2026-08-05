<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security\Api;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Reads the tenant claim from an authenticated token.
 *
 * The claim must come from a token whose signature has already been verified;
 * reading it from an unverified payload would let a caller name its own tenant.
 */
interface TenantClaimExtractorInterface
{
    public function extract(TokenInterface $token): string|int|null;
}
