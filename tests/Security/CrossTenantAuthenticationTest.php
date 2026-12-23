<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Security\TenantUserProvider;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\InMemoryMembershipProvider;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Membership;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;

/**
 * Defence 2 against cross-tenant session replay.
 *
 * A Symfony token records the user identifier, roles and firewall name, but
 * nothing identifying a tenant, so a session established on one tenant
 * deserializes intact on another. Without a membership check, a user
 * authenticated anywhere would be authenticated everywhere.
 *
 * These tests exercise the provider in isolation, with token binding out of the
 * picture, so the defence is proven to stand on its own.
 */
#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantUserProvider::class)]
final class CrossTenantAuthenticationTest extends TestCase
{
    private Tenant $acme;
    private Tenant $globex;
    private TenantContext $context;
    private InMemoryMembershipProvider $memberships;

    protected function setUp(): void
    {
        $this->acme = new Tenant(1, 'acme');
        $this->globex = new Tenant(2, 'globex');

        $this->context = new TenantContext(new NullIsolationStrategy());

        // alice belongs to acme only.
        $this->memberships = new InMemoryMembershipProvider([
            new Membership('alice', 1, permissions: ['post.publish']),
        ]);
    }

    private function provider(): TenantUserProvider
    {
        $decorated = new InMemoryUserProvider([
            'alice' => ['password' => 'x', 'roles' => ['ROLE_ADMIN']],
        ]);

        return new TenantUserProvider($decorated, $this->context, $this->memberships);
    }

    public function testRefreshesAUserWhoBelongsToTheActiveTenant(): void
    {
        $refreshed = $this->context->runFor($this->acme, fn () => $this->provider()
            ->refreshUser(new InMemoryUser('alice', 'x')));

        self::assertSame('alice', $refreshed->getUserIdentifier());
    }

    /**
     * The core scenario: alice's session from acme, replayed against globex.
     */
    public function testRejectsAUserWithNoMembershipInTheActiveTenant(): void
    {
        $this->expectException(UserNotFoundException::class);

        $this->context->runFor($this->globex, fn () => $this->provider()
            ->refreshUser(new InMemoryUser('alice', 'x')));
    }

    /**
     * UserNotFoundException specifically: ContextListener treats it as "not
     * found by provider" and discards the token. Any other exception would
     * escape as a 500 rather than deauthenticating.
     */
    public function testRejectionUsesSymfonysOwnDeauthenticationPath(): void
    {
        $this->expectException(UserNotFoundException::class);

        $this->context->runFor($this->globex, fn () => $this->provider()
            ->refreshUser(new InMemoryUser('alice', 'x')));
    }

    /**
     * Treating "no tenant" as "skip the check" would make every non-tenant
     * route an authentication bypass.
     */
    public function testFailsClosedWhenNoTenantIsActive(): void
    {
        $this->expectException(UserNotFoundException::class);

        $this->provider()->refreshUser(new InMemoryUser('alice', 'x'));
    }

    public function testRejectsAnInactiveMembership(): void
    {
        $this->memberships->add(new Membership('alice', 2, active: false));

        $this->expectException(UserNotFoundException::class);

        $this->context->runFor($this->globex, fn () => $this->provider()
            ->refreshUser(new InMemoryUser('alice', 'x')));
    }

    /**
     * Revocation must take effect on the next request, not when a token
     * happens to expire.
     */
    public function testRevokedMembershipIsRejectedImmediately(): void
    {
        $this->context->runFor($this->acme, fn () => $this->provider()
            ->refreshUser(new InMemoryUser('alice', 'x')));

        $this->memberships->add(new Membership('alice', 1, active: false));

        $this->expectException(UserNotFoundException::class);

        $this->context->runFor($this->acme, fn () => $this->provider()
            ->refreshUser(new InMemoryUser('alice', 'x')));
    }

    public function testLoadUserByIdentifierIsAlsoScopedToTheTenant(): void
    {
        $loaded = $this->context->runFor($this->acme, fn () => $this->provider()
            ->loadUserByIdentifier('alice'));

        self::assertSame('alice', $loaded->getUserIdentifier());

        $this->expectException(UserNotFoundException::class);

        $this->context->runFor($this->globex, fn () => $this->provider()
            ->loadUserByIdentifier('alice'));
    }

    public function testSameIdentifierInTwoTenantsResolvesIndependently(): void
    {
        $this->memberships->add(new Membership('alice', 2, permissions: ['post.read']));

        $inAcme = $this->context->runFor($this->acme, fn () => $this->memberships
            ->findMembership('alice', $this->acme)?->getPermissions());

        $inGlobex = $this->context->runFor($this->globex, fn () => $this->memberships
            ->findMembership('alice', $this->globex)?->getPermissions());

        self::assertSame(['post.publish'], $inAcme);
        self::assertSame(['post.read'], $inGlobex);
    }

    public function testSupportsWhateverTheWrappedProviderSupports(): void
    {
        self::assertTrue($this->provider()->supportsClass(InMemoryUser::class));
        self::assertFalse($this->provider()->supportsClass(\stdClass::class));
    }
}
