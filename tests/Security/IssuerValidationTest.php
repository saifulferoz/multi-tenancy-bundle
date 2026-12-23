<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Feroz\MultiTenancyBundle\Exception\IssuerMismatchException;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Security\Api\EntityTenantIssuerProvider;
use Feroz\MultiTenancyBundle\Security\Api\TenantIssuerAssertionListener;
use Feroz\MultiTenancyBundle\Security\Api\TenantIssuerAware;
use Feroz\MultiTenancyBundle\Security\Api\TenantIssuerExtractor;
use Feroz\MultiTenancyBundle\Security\Api\TenantIssuerProviderInterface;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tenant\TenantInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * One identity-provider realm per tenant, the usual Keycloak arrangement.
 *
 * The tenant claim inside a token proves nothing on its own: any realm the
 * application trusts can mint a token carrying any claim value. A token signed
 * by tenant B's realm and claiming `tenant: acme` is correctly signed and
 * passes the claim check. Only the issuer distinguishes them.
 */
#[CoversClass(Tenant::class)]
#[CoversClass(IssuerMismatchException::class)]
#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantIssuerAssertionListener::class)]
#[CoversClass(TenantIssuerExtractor::class)]
#[CoversClass(EntityTenantIssuerProvider::class)]
final class IssuerValidationTest extends TestCase
{
    private const string ACME_REALM = 'https://kc.example.com/realms/acme';
    private const string GLOBEX_REALM = 'https://kc.example.com/realms/globex';

    private TenantContext $context;
    private RealmTenant $acme;

    protected function setUp(): void
    {
        $this->context = new TenantContext(new NullIsolationStrategy());
        $this->acme = new RealmTenant(1, 'acme', self::ACME_REALM);
    }

    /**
     * @param array<string, mixed>|null $claims
     */
    private function token(?array $claims): TokenInterface
    {
        $token = new UsernamePasswordToken(new InMemoryUser('alice', null), 'api');

        if (null !== $claims) {
            $token->setAttribute('claims', $claims);
        }

        return $token;
    }

    private function listener(
        ?TokenInterface $token,
        ?TenantIssuerProviderInterface $issuers = null,
    ): TenantIssuerAssertionListener {
        $storage = new TokenStorage();

        if (null !== $token) {
            $storage->setToken($token);
        }

        return new TenantIssuerAssertionListener(
            $storage,
            $this->context,
            new TenantIssuerExtractor(),
            $issuers ?? new EntityTenantIssuerProvider(),
        );
    }

    private function event(): RequestEvent
    {
        return new RequestEvent(
            self::createStub(HttpKernelInterface::class),
            Request::create('https://api.example.com/v1/invoices'),
            HttpKernelInterface::MAIN_REQUEST,
        );
    }

    public function testATokenFromTheTenantsOwnRealmIsAccepted(): void
    {
        $listener = $this->listener($this->token(['iss' => self::ACME_REALM]));

        $this->context->runFor($this->acme, fn () => $listener->onKernelRequest($this->event()));

        $this->expectNotToPerformAssertions();
    }

    /**
     * The attack this exists for. Tenant B's realm signs a token whose tenant
     * claim says "acme" — correctly signed, claim matches, and only the issuer
     * reveals it came from the wrong provider.
     */
    public function testATokenFromAnotherTenantsRealmIsRejected(): void
    {
        $listener = $this->listener($this->token([
            'iss' => self::GLOBEX_REALM,
            'tenant' => 'acme',
        ]));

        $this->expectException(IssuerMismatchException::class);

        $this->context->runFor($this->acme, fn () => $listener->onKernelRequest($this->event()));
    }

    /**
     * Fail closed: a tenant that expects an issuer must not accept a token
     * without one, or the check becomes skippable by omitting the claim.
     */
    public function testATokenWithNoIssuerIsRejectedWhenTheTenantExpectsOne(): void
    {
        $listener = $this->listener($this->token(['sub' => 'alice']));

        $this->expectException(IssuerMismatchException::class);

        $this->context->runFor($this->acme, fn () => $listener->onKernelRequest($this->event()));
    }

    public function testATokenWithNoClaimsAtAllIsRejected(): void
    {
        $listener = $this->listener($this->token(null));

        $this->expectException(IssuerMismatchException::class);

        $this->context->runFor($this->acme, fn () => $listener->onKernelRequest($this->event()));
    }

    /**
     * A prefix must not pass: "…/realms/acme-evil" starts with "…/realms/acme".
     */
    public function testAnIssuerThatMerelyStartsWithTheExpectedOneIsRejected(): void
    {
        $listener = $this->listener($this->token(['iss' => self::ACME_REALM.'-evil']));

        $this->expectException(IssuerMismatchException::class);

        $this->context->runFor($this->acme, fn () => $listener->onKernelRequest($this->event()));
    }

    /**
     * A tenant on a shared realm has nothing to compare against; the claim
     * check in ApiTenantAssertionListener still applies.
     */
    public function testATenantWithNoConfiguredIssuerIsNotEnforced(): void
    {
        $sharedRealmTenant = new RealmTenant(3, 'initech', null);
        $listener = $this->listener($this->token(['iss' => self::GLOBEX_REALM]));

        $this->context->runFor($sharedRealmTenant, fn () => $listener->onKernelRequest($this->event()));

        $this->expectNotToPerformAssertions();
    }

    /**
     * A half-configured tenant must not compare against "".
     */
    public function testAnEmptyIssuerIsTreatedAsAbsentRatherThanMatchingEmptyString(): void
    {
        $halfConfigured = new RealmTenant(4, 'partial', '');
        $listener = $this->listener($this->token(['iss' => '']));

        $this->context->runFor($halfConfigured, fn () => $listener->onKernelRequest($this->event()));

        $this->expectNotToPerformAssertions();
    }

    public function testUnauthenticatedRequestsAreIgnored(): void
    {
        $listener = $this->listener(null);

        $this->context->runFor($this->acme, fn () => $listener->onKernelRequest($this->event()));

        $this->expectNotToPerformAssertions();
    }

    public function testRequestsWithNoTenantAreLeftToTheOtherListeners(): void
    {
        $listener = $this->listener($this->token(['iss' => self::GLOBEX_REALM]));

        $listener->onKernelRequest($this->event());

        $this->expectNotToPerformAssertions();
    }

    /**
     * The response must not disclose which realms exist.
     */
    public function testTheRejectionNamesNoIssuer(): void
    {
        $listener = $this->listener($this->token(['iss' => self::GLOBEX_REALM]));

        try {
            $this->context->runFor($this->acme, fn () => $listener->onKernelRequest($this->event()));
            self::fail('expected rejection');
        } catch (IssuerMismatchException $e) {
            self::assertStringNotContainsString('globex', $e->getMessage());
            self::assertStringNotContainsString('acme', $e->getMessage());
            self::assertStringNotContainsString('kc.example.com', $e->getMessage());
            self::assertSame(403, $e->getStatusCode());
        }
    }

    /**
     * Authenticators disagree about where they leave decoded claims.
     */
    public function testTheExtractorFindsIssuerInCommonClaimLocations(): void
    {
        $extractor = new TenantIssuerExtractor();

        foreach (['claims', 'payload', 'jwt_payload', 'token_payload'] as $bag) {
            $token = new UsernamePasswordToken(new InMemoryUser('alice', null), 'api');
            $token->setAttribute($bag, ['iss' => self::ACME_REALM]);

            self::assertSame(self::ACME_REALM, $extractor->extract($token), "bag: $bag");
        }
    }

    public function testTheExtractorAcceptsAnIssuerSetDirectlyOnTheToken(): void
    {
        $token = new UsernamePasswordToken(new InMemoryUser('alice', null), 'api');
        $token->setAttribute('iss', self::ACME_REALM);

        self::assertSame(self::ACME_REALM, (new TenantIssuerExtractor())->extract($token));
    }

    /**
     * The main request was already checked, with the same token.
     */
    public function testSubRequestsAreNotCheckedAgain(): void
    {
        $listener = $this->listener($this->token(['iss' => self::GLOBEX_REALM]));
        $event = new RequestEvent(
            self::createStub(HttpKernelInterface::class),
            Request::create('/'),
            HttpKernelInterface::SUB_REQUEST,
        );

        $this->context->runFor($this->acme, static fn () => $listener->onKernelRequest($event));

        $this->expectNotToPerformAssertions();
    }

    public function testATenantThatStoresNoIssuerHasNone(): void
    {
        self::assertNull((new EntityTenantIssuerProvider())->getIssuer(new Tenant(1, 'acme')));
    }
}

final class RealmTenant implements TenantInterface, TenantIssuerAware
{
    public function __construct(
        private readonly string|int $id,
        private readonly string $identifier,
        private readonly ?string $issuer,
    ) {
    }

    public function getId(): string|int
    {
        return $this->id;
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    public function isActive(): bool
    {
        return true;
    }

    public function getIssuer(): ?string
    {
        return $this->issuer;
    }
}
