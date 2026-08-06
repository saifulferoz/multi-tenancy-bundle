<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security\Api;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Reads the issuer from an authenticated token.
 *
 * Must read from a token whose signature has already been verified. Parsing an
 * unverified JWT payload would let a caller name its own issuer, which is worse
 * than not checking at all - it would look like a control while being none.
 */
interface TenantIssuerExtractorInterface
{
    public function extract(TokenInterface $token): ?string;
}
