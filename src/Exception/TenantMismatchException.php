<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Exception;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * An API token issued for one tenant was presented against another.
 *
 * 403 rather than 404: the caller is authenticated, just not here. The message
 * deliberately names neither tenant, so the endpoint cannot be used to discover
 * which tenants exist.
 */
final class TenantMismatchException extends AccessDeniedHttpException implements MultiTenancyExceptionInterface
{
    public static function create(): self
    {
        return new self('This credential is not valid for the requested tenant.');
    }
}
