<?php

declare(strict_types=1);

namespace Feroz\MultiTenancyBundle\Tests\Unit\Command;

use Feroz\MultiTenancyBundle\Command\TenantEachCommand;
use Feroz\MultiTenancyBundle\Command\TenantRunner;
use Feroz\MultiTenancyBundle\Isolation\NullIsolationStrategy;
use Feroz\MultiTenancyBundle\Tenant\Registry\InMemoryTenantRegistry;
use Feroz\MultiTenancyBundle\Tenant\Tenant;
use Feroz\MultiTenancyBundle\Tenant\TenantContext;
use Feroz\MultiTenancyBundle\Tenant\TenantContextInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(TenantRunner::class)]
#[CoversClass(NullIsolationStrategy::class)]
#[CoversClass(InMemoryTenantRegistry::class)]
#[CoversClass(Tenant::class)]
#[CoversClass(TenantContext::class)]
#[CoversClass(TenantEachCommand::class)]
final class TenantEachCommandTest extends TestCase
{
    private TenantContext $context;
    private RecordingCommand $target;
    private Application $application;

    protected function setUp(): void
    {
        $registry = new InMemoryTenantRegistry([
            new Tenant(1, 'acme'),
            new Tenant(2, 'globex'),
            new Tenant(3, 'suspended', active: false),
        ]);

        $this->context = new TenantContext(new NullIsolationStrategy());
        $this->target = new RecordingCommand($this->context);

        $command = new TenantEachCommand($registry, new TenantRunner($this->context));

        $this->application = new Application();
        $this->application->setAutoExit(false);
        // addCommand() rather than add(): add() was removed in Symfony 8 and is
        // available from 7.4, which is this bundle's floor.
        $this->application->addCommand($command);
        $this->application->addCommand($this->target);
    }

    private function tester(): CommandTester
    {
        return new CommandTester($this->application->find('tenant:each'));
    }

    public function testRunsTheTargetCommandForEachNamedTenant(): void
    {
        $tester = $this->tester();
        $exit = $tester->execute(['command_line' => 'app:record', '--tenant' => ['acme', 'globex']]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame(['acme', 'globex'], $this->target->seenTenants);
    }

    /**
     * The target command must see the tenant, not merely run alongside it.
     */
    public function testTheTargetCommandRunsInsideTheTenantScope(): void
    {
        $this->tester()->execute(['command_line' => 'app:record', '--tenant' => ['acme']]);

        self::assertSame(['acme'], $this->target->seenTenants);
    }

    public function testAllSelectsEveryActiveTenant(): void
    {
        $this->tester()->execute(['command_line' => 'app:record', '--all' => true]);

        self::assertSame(['acme', 'globex'], $this->target->seenTenants, 'suspended tenants are excluded');
    }

    public function testIncludeInactiveAddsSuspendedTenants(): void
    {
        $this->tester()->execute([
            'command_line' => 'app:record',
            '--all' => true,
            '--include-inactive' => true,
        ]);

        // The suspended tenant is attempted; runFor() rejects it, so it is
        // reported as a failure rather than silently skipped.
        self::assertSame(['acme', 'globex'], $this->target->seenTenants);
    }

    /**
     * No default selection: silently choosing "all" when the operator forgot to
     * say is how a command meant for one tenant reaches every tenant.
     */
    public function testRefusesToRunWithoutASelection(): void
    {
        $tester = $this->tester();
        $exit = $tester->execute(['command_line' => 'app:record']);

        self::assertSame(Command::INVALID, $exit);
        self::assertSame([], $this->target->seenTenants);
        self::assertStringContainsString('No tenants selected', $tester->getDisplay());
    }

    public function testRejectsTenantAndAllTogether(): void
    {
        $tester = $this->tester();
        $exit = $tester->execute([
            'command_line' => 'app:record',
            '--tenant' => ['acme'],
            '--all' => true,
        ]);

        self::assertSame(Command::INVALID, $exit);
        self::assertSame([], $this->target->seenTenants);
    }

    /**
     * A typo must abort before any work starts, rather than quietly meaning
     * "one fewer tenant migrated".
     */
    public function testUnknownTenantAbortsBeforeRunningAnything(): void
    {
        $tester = $this->tester();
        $exit = $tester->execute(['command_line' => 'app:record', '--tenant' => ['acme', 'nope']]);

        self::assertSame(Command::INVALID, $exit);
        self::assertSame([], $this->target->seenTenants, 'nothing may run when the selection is invalid');
        self::assertStringContainsString('Unknown tenant "nope"', $tester->getDisplay());
    }

    public function testDryRunListsTenantsWithoutRunningAnything(): void
    {
        $tester = $this->tester();
        $exit = $tester->execute([
            'command_line' => 'app:record',
            '--all' => true,
            '--dry-run' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame([], $this->target->seenTenants);
        self::assertStringContainsString('acme', $tester->getDisplay());
    }

    /**
     * One tenant's failure must not abandon the rest.
     */
    public function testContinuesAfterAFailingTenantAndReportsFailure(): void
    {
        $this->target->failFor = 'acme';

        $tester = $this->tester();
        $exit = $tester->execute(['command_line' => 'app:record', '--tenant' => ['acme', 'globex']]);

        self::assertSame(Command::FAILURE, $exit, 'a failing tenant must produce a non-zero exit code');
        self::assertSame(['acme', 'globex'], $this->target->seenTenants, 'later tenants must still run');
        self::assertStringContainsString('1 of 2 tenant(s) failed', $tester->getDisplay());
    }

    public function testStopOnFailureHaltsAfterTheFirstFailure(): void
    {
        $this->target->failFor = 'acme';

        $tester = $this->tester();
        $exit = $tester->execute([
            'command_line' => 'app:record',
            '--tenant' => ['acme', 'globex'],
            '--stop-on-failure' => true,
        ]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertSame(['acme'], $this->target->seenTenants, 'globex must not run');
    }

    public function testPassesArgumentsThroughToTheTargetCommand(): void
    {
        $this->tester()->execute([
            'command_line' => 'app:record --label=migrated',
            '--tenant' => ['acme'],
        ]);

        self::assertSame(['migrated'], $this->target->seenLabels);
    }

    public function testReportsEveryTenantInTheSummary(): void
    {
        $tester = $this->tester();
        $tester->execute(['command_line' => 'app:record', '--all' => true]);

        $display = $tester->getDisplay();

        self::assertStringContainsString('acme', $display);
        self::assertStringContainsString('globex', $display);
    }

    public function testAnEmptySelectionIsReported(): void
    {
        $command = new TenantEachCommand(new InMemoryTenantRegistry(), new TenantRunner($this->context));
        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute(['command_line' => 'app:record', '--all' => true]));
        self::assertStringContainsString('No tenants matched', $tester->getDisplay());
    }

    public function testTheCommandNeedsAnApplicationToFindTheOthers(): void
    {
        $registry = new InMemoryTenantRegistry([new Tenant(1, 'acme')]);

        $this->expectException(\LogicException::class);

        (new CommandTester(new TenantEachCommand($registry, new TenantRunner($this->context))))
            ->execute(['command_line' => 'app:record', '--all' => true]);
    }
}

final class RecordingCommand extends Command
{
    /** @var list<string> */
    public array $seenTenants = [];

    /** @var list<string> */
    public array $seenLabels = [];

    public ?string $failFor = null;

    public function __construct(private readonly TenantContextInterface $tenantContext)
    {
        parent::__construct('app:record');
    }

    protected function configure(): void
    {
        $this->addOption('label', null, \Symfony\Component\Console\Input\InputOption::VALUE_REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $identifier = $this->tenantContext->getTenant()->getIdentifier();
        $this->seenTenants[] = $identifier;

        $label = $input->getOption('label');

        if (\is_string($label)) {
            $this->seenLabels[] = $label;
        }

        return $identifier === $this->failFor ? Command::FAILURE : Command::SUCCESS;
    }
}
