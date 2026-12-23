<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Security\TenantBoundTokenInterface;
use Feroz\MultiTenancyBundle\Security\TenantOwnedInterface;
use Feroz\MultiTenancyBundle\Security\TenantPermissionVoter;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\InMemoryMembershipProvider;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Membership;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantPermissionVoter::class)]
final class TenantPermissionVoterTest extends TestCase
{
    private Tenant $acme;
    private Tenant $globex;
    private TenantContext $context;
    private InMemoryMembershipProvider $memberships;
    private TenantPermissionVoter $voter;

    protected function setUp(): void
    {
        $this->acme = new Tenant(1, 'acme');
        $this->globex = new Tenant(2, 'globex');
        $this->context = new TenantContext(new NullIsolationStrategy());

        // "Editor" means different things in the two tenants: in acme it may
        // publish, in globex it may not.
        $this->memberships = new InMemoryMembershipProvider([
            new Membership('alice', 1, roles: ['Editor'], permissions: ['post.read', 'post.publish']),
            new Membership('alice', 2, roles: ['Editor'], permissions: ['post.read']),
        ]);

        $this->voter = new TenantPermissionVoter($this->context, $this->memberships);
    }

    private function token(string $user = 'alice'): TokenInterface
    {
        return new UsernamePasswordToken(new InMemoryUser($user, 'x'), 'main');
    }

    private function vote(string $attribute, mixed $subject = null, ?TokenInterface $token = null): int
    {
        return $this->voter->vote($token ?? $this->token(), $subject, [$attribute]);
    }

    public function testGrantsAPermissionHeldInTheActiveTenant(): void
    {
        $result = $this->context->runFor($this->acme, fn (): int => $this->vote('post.publish'));

        self::assertSame(VoterInterface::ACCESS_GRANTED, $result);
    }

    /**
     * The same role name, the same user, a different tenant, a different
     * answer. Symfony's role_hierarchy cannot express this: it is compiled into
     * the container, one hierarchy per application.
     */
    public function testTheSameRoleMeansDifferentThingsInDifferentTenants(): void
    {
        $inAcme = $this->context->runFor($this->acme, fn (): int => $this->vote('post.publish'));
        $inGlobex = $this->context->runFor($this->globex, fn (): int => $this->vote('post.publish'));

        self::assertSame(VoterInterface::ACCESS_GRANTED, $inAcme);
        self::assertSame(VoterInterface::ACCESS_DENIED, $inGlobex);
    }

    public function testDeniesAPermissionTheMembershipDoesNotHold(): void
    {
        $result = $this->context->runFor($this->acme, fn (): int => $this->vote('billing.manage'));

        self::assertSame(VoterInterface::ACCESS_DENIED, $result);
    }

    public function testDeniesWhenTheUserHasNoMembership(): void
    {
        $result = $this->context->runFor(
            $this->acme,
            fn (): int => $this->vote('post.read', null, $this->token('mallory')),
        );

        self::assertSame(VoterInterface::ACCESS_DENIED, $result);
    }

    public function testFailsClosedWithNoActiveTenant(): void
    {
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote('post.read'));
    }

    public function testDeniesAnInactiveMembership(): void
    {
        $this->memberships->add(new Membership('bob', 1, permissions: ['post.read'], active: false));

        $result = $this->context->runFor(
            $this->acme,
            fn (): int => $this->vote('post.read', null, $this->token('bob')),
        );

        self::assertSame(VoterInterface::ACCESS_DENIED, $result);
    }

    /**
     * The IDOR guard: a permission that is genuinely held must not be usable
     * against another tenant's object.
     */
    public function testDeniesWhenTheSubjectBelongsToAnotherTenant(): void
    {
        $foreignPost = new OwnedSubject(2);

        $result = $this->context->runFor($this->acme, fn (): int => $this->vote('post.publish', $foreignPost));

        self::assertSame(VoterInterface::ACCESS_DENIED, $result);
    }

    public function testGrantsWhenTheSubjectBelongsToTheActiveTenant(): void
    {
        $ownPost = new OwnedSubject(1);

        $result = $this->context->runFor($this->acme, fn (): int => $this->vote('post.publish', $ownPost));

        self::assertSame(VoterInterface::ACCESS_GRANTED, $result);
    }

    /**
     * An unassigned owner must not read as "belongs to everyone".
     */
    public function testDeniesASubjectWithNoTenantAssigned(): void
    {
        $orphan = new OwnedSubject(null);

        $result = $this->context->runFor($this->acme, fn (): int => $this->vote('post.publish', $orphan));

        self::assertSame(VoterInterface::ACCESS_DENIED, $result);
    }

    /**
     * Defence in depth: on a stateless firewall the provider check does not
     * run, so the voter verifies the token's tenant itself.
     */
    public function testDeniesATokenBoundToAnotherTenant(): void
    {
        $token = new TenantBoundStubToken('alice', 2);

        $result = $this->context->runFor($this->acme, fn (): int => $this->vote('post.publish', null, $token));

        self::assertSame(VoterInterface::ACCESS_DENIED, $result);
    }

    public function testGrantsWhenTheTokenIsBoundToTheActiveTenant(): void
    {
        $token = new TenantBoundStubToken('alice', 1);

        $result = $this->context->runFor($this->acme, fn (): int => $this->vote('post.publish', null, $token));

        self::assertSame(VoterInterface::ACCESS_GRANTED, $result);
    }

    /**
     * ROLE_ and IS_ attributes belong to Symfony's own voters; abstaining lets
     * the standard hierarchy keep working alongside tenant permissions.
     */
    public function testAbstainsFromSymfonyRoleAttributes(): void
    {
        $result = $this->context->runFor($this->acme, fn (): int => $this->vote('ROLE_ADMIN'));

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $result);
    }

    public function testAbstainsFromIsAuthenticatedAttributes(): void
    {
        $result = $this->context->runFor($this->acme, fn (): int => $this->vote('IS_AUTHENTICATED_FULLY'));

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $result);
    }
}

final readonly class OwnedSubject implements TenantOwnedInterface
{
    public function __construct(private string|int|null $tenantId)
    {
    }

    public function getTenantId(): string|int|null
    {
        return $this->tenantId;
    }
}

final class TenantBoundStubToken extends UsernamePasswordToken implements TenantBoundTokenInterface
{
    public function __construct(string $user, private readonly string|int|null $tenantId)
    {
        parent::__construct(new InMemoryUser($user, 'x'), 'main');
    }

    public function getTenantId(): string|int|null
    {
        return $this->tenantId;
    }
}
