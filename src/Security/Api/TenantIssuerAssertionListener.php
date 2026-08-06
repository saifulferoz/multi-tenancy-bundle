<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security\Api;

use Feroz\MultiTenancyBundle\Exception\IssuerMismatchException;
use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Rejects a token issued by another tenant's identity provider.
 *
 * With one realm per tenant - the usual Keycloak arrangement - the tenant claim
 * inside a token proves nothing on its own. Any realm the application trusts
 * can mint a token carrying any claim value, so a token signed by tenant B's
 * realm and claiming `tenant: acme` is correctly signed and passes the claim
 * check in ApiTenantAssertionListener. The issuer is what actually distinguishes
 * them.
 *
 * Runs at kernel.request priority 5: after the firewall (8) authenticates, and
 * just before ApiTenantAssertionListener (4), so a token from the wrong provider
 * is rejected before its claims are trusted for anything.
 */
final class TenantIssuerAssertionListener
{
    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly TenantContextInterface $tenantContext,
        private readonly TenantIssuerExtractorInterface $extractor,
        private readonly TenantIssuerProviderInterface $issuers,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokenStorage->getToken();

        if (null === $token || !$this->tenantContext->hasTenant()) {
            return;
        }

        $tenant = $this->tenantContext->getTenant();
        $expected = $this->issuers->getIssuer($tenant);

        if (null === $expected) {
            // This tenant has no dedicated issuer - a shared realm, or an
            // application that only uses issuer binding for some tenants.
            // Nothing to compare against, so nothing to enforce.
            return;
        }

        $actual = $this->extractor->extract($token);

        if (null === $actual) {
            // The tenant expects a specific issuer and the token does not
            // present one. Fail closed: accepting it would mean the check is
            // skippable by anyone whose token omits the claim, which is exactly
            // the token an attacker would craft.
            $this->logger?->critical('Rejecting request: tenant expects an issuer but the token has none.', [
                'tenant' => $tenant->getIdentifier(),
                'user' => $token->getUserIdentifier(),
            ]);

            throw IssuerMismatchException::create();
        }

        // Exact match, not a prefix or substring: "https://kc/realms/acme-evil"
        // starts with "https://kc/realms/acme".
        if (!hash_equals($expected, $actual)) {
            $this->logger?->critical('Rejecting request: token issued by another tenant\'s provider.', [
                'tenant' => $tenant->getIdentifier(),
                'expected_issuer' => $expected,
                'actual_issuer' => $actual,
                'user' => $token->getUserIdentifier(),
            ]);

            throw IssuerMismatchException::create();
        }
    }
}
