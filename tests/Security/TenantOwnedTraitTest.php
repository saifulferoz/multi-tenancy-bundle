<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Security;

use Doctrine\ORM\Events;
use Feroz\MultiTenancyBundle\Doctrine\EventListener\TenantWriteListener;
use Feroz\MultiTenancyBundle\Doctrine\TenantMetadataRegistry;
use Feroz\MultiTenancyBundle\Doctrine\TenantOwnedTrait;
use Feroz\MultiTenancyBundle\Isolation\Discriminator\DiscriminatorIsolationStrategy;
use Feroz\MultiTenancyBundle\Security\TenantOwnedInterface;
use Feroz\MultiTenancyBundle\Security\TenantPermissionVoter;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\InMemoryMembershipProvider;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\Membership;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\TenantFilter;
use Feroz\MultiTenancyBundle\Tests\Security\Fixtures\TraitBackedNote;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The trait exists to collapse four repeated things into one. These tests prove
 * an entity using it satisfies every layer that reads the tenant field, so
 * nobody has to take that on trust.
 */
#[CoversClass(TenantWriteListener::class)]
#[CoversClass(TenantMetadataRegistry::class)]
#[CoversClass(DiscriminatorIsolationStrategy::class)]
#[CoversClass(TenantPermissionVoter::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantOwnedTrait::class)]
final class TenantOwnedTraitTest extends DoctrineTestCase
{
    private TenantContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = new TenantContext(
            new DiscriminatorIsolationStrategy($this->entityManager, 'tenant', TenantFilter::PARAMETER),
            $this->entityManager,
        );

        $this->entityManager->getEventManager()->addEventListener(
            [Events::onFlush],
            new TenantWriteListener($this->context, new TenantMetadataRegistry()),
        );
    }

    private function note(int $id, string $body): TraitBackedNote
    {
        $note = new TraitBackedNote();
        $note->id = $id;
        $note->body = $body;

        return $note;
    }

    /**
     * The listener assigns the tenant on insert, so the property never has to
     * be set by hand.
     */
    public function testTheTenantIsAssignedOnInsertWithoutAnyUserCode(): void
    {
        $this->context->runFor(new Tenant(1, 'acme'), function (): void {
            $this->entityManager->persist($this->note(1, 'hello'));
            $this->entityManager->flush();
        });

        $stored = $this->entityManager->getConnection()
            ->fetchOne('SELECT tenant_id FROM trait_note WHERE id = 1');

        self::assertSame(1, $stored);
    }

    public function testTheDiscriminatorFilterScopesReads(): void
    {
        $this->entityManager->getConnection()
            ->executeStatement("INSERT INTO trait_note VALUES (2, 2, 'globex note')");

        $found = $this->context->runFor(
            new Tenant(1, 'acme'),
            fn (): ?TraitBackedNote => $this->entityManager->find(TraitBackedNote::class, 2),
        );

        self::assertNull($found, "acme must not read globex's row");
    }

    /**
     * The reason the trait implements the accessor at all: without
     * TenantOwnedInterface the voter's ownership check silently does nothing.
     */
    public function testTheVoterCanCheckOwnership(): void
    {
        $memberships = new InMemoryMembershipProvider([
            new Membership('alice', 1, permissions: ['note.edit']),
        ]);
        $voter = new TenantPermissionVoter($this->context, $memberships);
        $token = new UsernamePasswordToken(new InMemoryUser('alice', 'x'), 'main');

        $foreign = $this->note(3, 'globex note');
        $foreign->setTenantIdForTest(2);

        $result = $this->context->runFor(
            new Tenant(1, 'acme'),
            fn (): int => $voter->vote($token, $foreign, ['note.edit']),
        );

        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $result,
            "a held permission must not apply to another tenant's row",
        );
    }

    public function testTheTraitSatisfiesTenantOwnedInterface(): void
    {
        self::assertContains(TenantOwnedInterface::class, class_implements(TraitBackedNote::class));
    }

    /**
     * Unset until the first flush, and never read as "belongs to everyone".
     */
    public function testAFreshEntityHasNoTenantYet(): void
    {
        self::assertNull($this->note(5, 'x')->getTenantId());
    }
}
