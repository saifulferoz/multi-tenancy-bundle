<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Functional;

use Feroz\MultiTenancyBundle\Exception\CrossTenantWriteException;
use Feroz\MultiTenancyBundle\Exception\NoTenantResolvedException;
use Feroz\MultiTenancyBundle\Exception\UnknownTenantException;
use Feroz\MultiTenancyBundle\Tests\Functional\App\TenantData\Template;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * One tenant, the shared owner, holds rows that every tenant may read.
 */
final class SharedOwnerTest extends FunctionalTestCase
{
    private const int ACME = 1;
    private const int GLOBEX = 2;
    private const int PLATFORM = 3;

    public function testATenantReadsItsOwnRowsAndTheSharedOnes(): void
    {
        $this->bootWithTemplates();

        self::assertSame(['acme template', 'shared template'], $this->as('acme', $this->templateTitles(...)));
        self::assertSame(['globex template', 'shared template'], $this->as('globex', $this->templateTitles(...)));
    }

    /**
     * Doctrine caches the SQL of a DQL query, filter included.
     */
    public function testTheSameDqlQueryFollowsTheTenant(): void
    {
        $this->bootWithTemplates();
        $titles = fn (): array => $this->entityManager()
            ->createQuery('SELECT t.title FROM '.Template::class.' t ORDER BY t.title')
            ->getSingleColumnResult();

        self::assertSame(['acme template', 'shared template'], $this->as('acme', $titles));
        self::assertSame(['globex template', 'shared template'], $this->as('globex', $titles));
        self::assertSame(['shared template'], $this->as('platform', $titles));
        self::assertSame(['acme template', 'shared template'], $this->as('acme', $titles));
    }

    /**
     * An OR in the caller's own condition must not widen the tenant condition.
     */
    public function testACallersOrConditionDoesNotReachAnotherTenant(): void
    {
        $this->bootWithTemplates();

        $titles = $this->as('acme', fn (): array => $this->entityManager()
            ->createQuery('SELECT t.title FROM '.Template::class.' t WHERE t.tenantId = 2 OR 1 = 1 ORDER BY t.title')
            ->getSingleColumnResult());

        self::assertSame(['acme template', 'shared template'], $titles);
    }

    public function testTheSharedOwnerDoesNotReadTenantsRows(): void
    {
        $this->bootWithTemplates();

        self::assertSame(['shared template'], $this->as('platform', $this->templateTitles(...)));
    }

    public function testAnEntityThatDoesNotOptInStaysPrivate(): void
    {
        $this->bootWithTemplates();
        $this->entityManager()->getConnection()->insert('invoice', ['tenant_id' => self::PLATFORM, 'title' => 'platform invoice']);

        self::assertSame(['acme invoice'], $this->as('acme', $this->invoiceTitles(...)));
    }

    public function testFindingByIdFollowsTheSameRule(): void
    {
        $this->bootWithTemplates();

        [$own, $shared, $foreign] = $this->as('acme', fn (): array => [
            $this->find(self::ACME)?->title,
            $this->find(self::PLATFORM)?->title,
            $this->find(self::GLOBEX)?->title,
        ]);

        self::assertSame('acme template', $own);
        self::assertSame('shared template', $shared);
        self::assertNull($foreign);
    }

    public function testATenantCannotChangeASharedRow(): void
    {
        $this->bootWithTemplates();

        try {
            $this->as('acme', function (): void {
                $this->sharedTemplate()->title = 'changed by acme';
                $this->entityManager()->flush();
            });
            self::fail('The write should have been refused.');
        } catch (CrossTenantWriteException) {
        }

        self::assertSame('shared template', $this->storedTitle(self::PLATFORM));
    }

    public function testATenantCannotDeleteASharedRow(): void
    {
        $this->bootWithTemplates();

        try {
            $this->as('acme', function (): void {
                $this->entityManager()->remove($this->sharedTemplate());
                $this->entityManager()->flush();
            });
            self::fail('The delete should have been refused.');
        } catch (CrossTenantWriteException) {
        }

        self::assertSame('shared template', $this->storedTitle(self::PLATFORM));
    }

    public function testATenantCannotCreateASharedRow(): void
    {
        $this->bootWithTemplates();

        $this->expectException(CrossTenantWriteException::class);

        $this->as('acme', function (): void {
            $template = new Template('posing as shared');
            $template->tenantId = self::PLATFORM;
            $this->entityManager()->persist($template);
            $this->entityManager()->flush();
        });
    }

    public function testNewRowsBelongToWhoeverIsActive(): void
    {
        $this->bootWithTemplates();
        $create = function (string $title): void {
            $this->entityManager()->persist(new Template($title));
            $this->entityManager()->flush();
        };

        $this->as('acme', static fn () => $create('new private'));
        $this->as('platform', static fn () => $create('new shared'));

        self::assertSame(['globex template', 'new shared', 'shared template'], $this->as('globex', $this->templateTitles(...)));
    }

    public function testTheSharedOwnerCanChangeASharedRow(): void
    {
        $this->bootWithTemplates();

        $this->as('platform', function (): void {
            $this->sharedTemplate()->title = 'updated';
            $this->entityManager()->flush();
        });

        self::assertSame(['acme template', 'updated'], $this->as('acme', $this->templateTitles(...)));
    }

    /**
     * Suspending the owner stops people working as it. Every other tenant
     * still depends on its rows.
     */
    public function testASuspendedSharedOwnerStillShares(): void
    {
        $this->bootWithTemplates();
        $this->entityManager()->getConnection()->update('organisation', ['active' => 0], ['id' => self::PLATFORM]);

        self::assertSame(['acme template', 'shared template'], $this->as('acme', $this->templateTitles(...)));
    }

    public function testReadingWithNoTenantIsStillRefused(): void
    {
        $this->bootWithTemplates();
        $this->as('acme', $this->templateTitles(...));

        $this->expectException(NoTenantResolvedException::class);

        $this->templateTitles();
    }

    /**
     * @param array<string, mixed> $tenancy
     */
    #[DataProvider('sharingIsOff')]
    public function testWithoutASharedOwnerATenantReadsOnlyItsOwnRows(array $tenancy): void
    {
        $this->bootWithTemplates($tenancy);

        self::assertSame(['acme template'], $this->as('acme', $this->templateTitles(...)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function sharingIsOff(): iterable
    {
        yield 'not configured' => [[]];
        yield 'null' => [['shared_owner' => null]];
        // An environment variable can only switch this off by being empty.
        yield 'empty environment variable' => [['shared_owner' => '%env(default::MT_TEST_UNSET_SHARED_OWNER)%']];
        yield 'empty' => [['shared_owner' => '']];
    }

    /**
     * Falling back to "own rows only" would hide the mistake: shared rows would
     * just be missing.
     */
    public function testAnUnknownSharedOwnerIsRefused(): void
    {
        $this->bootWithTemplates(['shared_owner' => 'platfrom']);

        $this->expectException(UnknownTenantException::class);
        $this->expectExceptionMessage('platfrom');

        $this->as('acme', $this->templateTitles(...));
    }

    /**
     * @param array<string, mixed> $tenancy
     */
    private function bootWithTemplates(array $tenancy = ['shared_owner' => 'platform']): void
    {
        $this->bootDiscriminator($tenancy);
        $connection = $this->entityManager()->getConnection();
        $connection->insert('organisation', ['id' => self::PLATFORM, 'identifier' => 'platform', 'active' => 1]);
        // Ids equal tenant ids, so a test can name a row by its owner.
        foreach ([self::ACME => 'acme', self::GLOBEX => 'globex', self::PLATFORM => 'shared'] as $id => $label) {
            $connection->insert('template', ['id' => $id, 'tenant_id' => $id, 'title' => $label.' template']);
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function as(string $tenant, callable $work): mixed
    {
        return $this->context()->runFor($this->tenant($tenant), $work);
    }

    /**
     * @return list<string>
     */
    private function templateTitles(): array
    {
        return array_map(
            static fn (Template $template): string => $template->title,
            array_values($this->entityManager()->getRepository(Template::class)->findBy([], ['title' => 'ASC'])),
        );
    }

    private function find(int $id): ?Template
    {
        return $this->entityManager()->find(Template::class, $id);
    }

    private function sharedTemplate(): Template
    {
        $template = $this->find(self::PLATFORM);
        self::assertNotNull($template);

        return $template;
    }

    private function storedTitle(int $id): mixed
    {
        return $this->entityManager()->getConnection()->fetchOne('SELECT title FROM template WHERE id = ?', [$id]);
    }
}
