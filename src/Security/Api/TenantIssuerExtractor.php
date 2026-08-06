<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security\Api;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Default extractor: reads `iss` from the verified claims an authenticator left
 * on the token.
 *
 * Authenticators disagree about where they put claims, so the common shapes are
 * checked in turn. If none matches, the extractor returns null and the listener
 * decides what that means - it does not guess, and it never parses the raw JWT
 * itself, because an unverified payload is attacker-controlled.
 */
final class TenantIssuerExtractor implements TenantIssuerExtractorInterface
{
    /**
     * Token attributes that commonly hold the decoded claim set.
     */
    private const array CLAIM_BAGS = ['claims', 'payload', 'jwt_payload', 'token_payload'];

    /**
     * @param list<string> $claimBags additional attribute names to inspect
     */
    public function __construct(
        private readonly string $issuerClaim = 'iss',
        private readonly array $claimBags = [],
    ) {
    }

    public function extract(TokenInterface $token): ?string
    {
        // A token may expose the issuer directly, which is the cheapest case.
        $direct = $this->readAttribute($token, $this->issuerClaim);

        if (null !== $direct) {
            return $direct;
        }

        foreach ([...$this->claimBags, ...self::CLAIM_BAGS] as $bag) {
            if (!$token->hasAttribute($bag)) {
                continue;
            }

            $claims = $token->getAttribute($bag);

            if (\is_array($claims) && \is_string($claims[$this->issuerClaim] ?? null)) {
                return $claims[$this->issuerClaim];
            }
        }

        return null;
    }

    private function readAttribute(TokenInterface $token, string $name): ?string
    {
        if (!$token->hasAttribute($name)) {
            return null;
        }

        $value = $token->getAttribute($name);

        return \is_string($value) ? $value : null;
    }
}
