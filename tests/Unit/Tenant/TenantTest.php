<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\Tenant;

use Feroz\MultiTenancyBundle\Exception\InvalidTenantIdentifierException;
use Feroz\MultiTenancyBundle\Tenant\Registry\InMemoryTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Tenant::class)]
#[CoversClass(InMemoryTenantRegistry::class)]
#[CoversClass(InvalidTenantIdentifierException::class)]
final class TenantTest extends TestCase
{
    /**
     * Identifiers reach a DSN and CREATE DATABASE.
     *
     * @return iterable<string, array{string}>
     */
    public static function unsafeIdentifiers(): iterable
    {
        yield 'path traversal' => ['../globex'];
        yield 'sql' => ['acme; drop database globex'];
        yield 'trailing newline' => ["acme\n"];
        yield 'uppercase' => ['Acme'];
        yield 'leading hyphen' => ['-acme'];
        yield 'empty' => [''];
        yield 'longer than a dns label' => [str_repeat('a', 64)];
    }

    #[DataProvider('unsafeIdentifiers')]
    public function testAnUnsafeIdentifierIsRejected(string $identifier): void
    {
        $this->expectException(InvalidTenantIdentifierException::class);

        new Tenant(1, $identifier);
    }

    public function testTheRegistryFindsTenantsByIdentifierAndId(): void
    {
        $acme = new Tenant(1, 'acme');
        $registry = new InMemoryTenantRegistry([$acme, new Tenant(2, 'globex')]);

        self::assertSame($acme, $registry->findByIdentifier('acme'));
        self::assertSame($acme, $registry->findById(1));
        self::assertNull($registry->findByIdentifier('nope'));
        self::assertNull($registry->findById(9));
        self::assertCount(2, [...$registry->all()]);
    }

    /**
     * An id taken from a token or a URL is a string; the entity's is not.
     */
    public function testAnIdIsFoundWhateverItsType(): void
    {
        $registry = new InMemoryTenantRegistry([new Tenant(1, 'acme')]);

        self::assertSame('acme', $registry->findById('1')?->getIdentifier());
    }
}
