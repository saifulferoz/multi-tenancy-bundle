<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security\Fixtures;

use Feroz\MultiTenancyBundle\Security\TenantBoundTokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\AbstractToken;
use Symfony\Component\Security\Core\User\UserInterface;

final class TenantBoundToken extends AbstractToken implements TenantBoundTokenInterface
{
    public function __construct(UserInterface $user, private readonly string|int|null $tenantId)
    {
        parent::__construct($user->getRoles());
        $this->setUser($user);
    }

    public function getTenantId(): string|int|null
    {
        return $this->tenantId;
    }
}
