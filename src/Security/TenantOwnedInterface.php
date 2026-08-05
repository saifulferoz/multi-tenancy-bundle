<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Security;

/**
 * A subject that belongs to a tenant, so the voter can check ownership.
 *
 * Without this the voter can only ask "may this user do X?", never "may this
 * user do X *to this object*?", which leaves an IDOR: a legitimate permission
 * applied to another tenant's row.
 */
interface TenantOwnedInterface
{
    public function getTenantId(): string|int|null;
}
