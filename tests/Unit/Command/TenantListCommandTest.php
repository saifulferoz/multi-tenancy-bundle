<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\Command;

use Feroz\MultiTenancyBundle\Command\TenantListCommand;
use Feroz\MultiTenancyBundle\Tenant\Registry\InMemoryTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(InMemoryTenantRegistry::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantListCommand::class)]
final class TenantListCommandTest extends TestCase
{
    public function testListsTenantsWithTheirStatus(): void
    {
        $tester = new CommandTester(new TenantListCommand(new InMemoryTenantRegistry([
            new Tenant(1, 'acme'),
            new Tenant(2, 'suspended', active: false),
        ])));

        $exit = $tester->execute([]);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('acme', $display);
        self::assertStringContainsString('active', $display);
        self::assertStringContainsString('suspended', $display);
        self::assertStringContainsString('2 tenant(s)', $display);
    }

    /**
     * An empty registry is the default state, so the message has to point at
     * the configuration rather than look like a broken command.
     */
    public function testEmptyRegistryExplainsHowToConfigureOne(): void
    {
        $tester = new CommandTester(new TenantListCommand(new InMemoryTenantRegistry()));

        $exit = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('registry.entity', $tester->getDisplay());
    }
}
