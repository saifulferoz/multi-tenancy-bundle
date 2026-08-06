<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * A token was issued by an identity provider other than the active tenant's.
 *
 * With one realm per tenant, this is the check that actually binds a token to a
 * tenant: any realm the application trusts can mint a token carrying any tenant
 * claim, so a correctly-signed token from the wrong realm passes a claim check
 * and fails only here.
 *
 * 403 rather than 401: the caller authenticated successfully, just not against
 * this tenant's provider. The message names neither issuer, so the endpoint
 * cannot be used to discover which realms exist.
 */
final class IssuerMismatchException extends AccessDeniedHttpException implements MultiTenancyExceptionInterface
{
    public static function create(): self
    {
        return new self('This credential was not issued for the requested tenant.');
    }
}
