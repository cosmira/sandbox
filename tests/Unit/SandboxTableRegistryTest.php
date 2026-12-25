<?php

declare(strict_types=1);

namespace Cosmira\Sandbox\Tests\Unit;

use Cosmira\Sandbox\Backends\EloquentSandboxBackend;
use Cosmira\Sandbox\Eloquent\TableContext;
use Cosmira\Sandbox\Exceptions\SandboxException;
use Cosmira\Sandbox\HasSandbox;
use Cosmira\Sandbox\SandboxTable;
use Cosmira\Sandbox\Support\SandboxModelRegistry;
use Cosmira\Sandbox\Tests\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class SandboxTableRegistryTest extends TestCase
{
    #[Test]
    public function disjointPhysicalNamesPassBothOverlapChecks(): void
    {
        $table = new SandboxTable('memberships', ['id']);

        $this->expectNotToPerformAssertions();
        $table->ensureSeparate(new SandboxTable('roles', ['id']));
        $table->ensureSeparateModel('members', 'members_sb');
    }

    #[Test]
    public function aDuplicateInTheMiddleOfABatchDoesNotHideLaterTables(): void
    {
        $registry = new SandboxModelRegistry();
        $context = new TableContext($registry);
        $connection = DB::connection();
        $first = new SandboxTable('first', ['id']);

        $registry->registerTables($connection, $first, $first, new SandboxTable('last', ['id']));

        $this->assertSame('last_sb', $context->resolveTable('last', $connection, true));
    }

    #[Test]
    public function anUnknownTableIsNotTreatedAsAReadOnlyView(): void
    {
        $registry = new SandboxModelRegistry();
        $registry->registerTables(DB::connection(), SandboxTable::view('paths'));

        $this->expectNotToPerformAssertions();
        $registry->ensureTableSupportsSync('other');
    }

    #[Test]
    public function repeatedPivotLookupsDoNotReconstructTheRegisteredModels(): void
    {
        $registry = new SandboxModelRegistry();
        $connection = DB::connection();
        $registry->register(RegistryTableModel::class);
        $registry->registerTables($connection, new SandboxTable('links', ['id']));
        $registry->resolveTable('links', $connection, false);
        RegistryTableModel::$instances = 0;

        $this->assertSame('links_sb', $registry->resolveTable('links', $connection, true));
        $this->assertSame(0, RegistryTableModel::$instances);
    }

    #[Test]
    public function resolvesEachRegisteredTableAndLeavesUnknownTablesAlone(): void
    {
        $registry = new SandboxModelRegistry();
        $connection = DB::connection();
        $registry->registerTables(
            $connection,
            new SandboxTable('first', ['id']),
            new SandboxTable('second', ['id']),
        );
        foreach (['first', 'second'] as $name) {
            $this->assertSame($name.'_sb', $registry->resolveTable($name, $connection, true));
            $this->assertSame($name, $registry->resolveTable($name.'_sb', $connection, false));
        }
        $this->assertNull($registry->resolveTable('unknown', $connection, true));
    }

    #[Test]
    #[DataProvider('conflictingNames')]
    public function overlappingNamesReportTheConflictingTable(string $active, string $draft): void
    {
        $registry = new SandboxModelRegistry();
        $registry->registerTables(
            DB::connection(),
            new SandboxTable('first', ['id']),
        );
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Conflicting sandbox table registration: '.$active);
        $registry->registerTables(
            DB::connection(),
            new SandboxTable($active, ['id'], sandboxTable: $draft ?? $active.'_sb'),
        );
    }

    public static function conflictingNames(): iterable
    {
        yield ['first', 'other_draft'];
        yield ['first_sb', 'other_draft'];
        yield ['other', 'first'];
        yield ['other', 'first_sb'];
    }

    #[Test]
    #[DataProvider('connectionOperations')]
    public function registeredTablesRejectAnotherConnection(string $operation): void
    {
        $registry = new SandboxModelRegistry();
        $connection = DB::connection();
        $other = $this->createStub(Connection::class);
        $registry->registerTables(
            $connection,
            new SandboxTable('first', ['id']),
        );
        $this->expectException(SandboxException::class);
        $this->expectExceptionMessage('Registered tables must use the sandbox context connection.');
        match ($operation) {
            'register' => $registry->registerTables(
                $other,
                new SandboxTable('second', ['id']),
            ),
            'resolve'  => $registry->resolveTable('first', $other, true),
            'context'  => $registry->usingTables(
                true,
                fn () => $this->fail('Wrong connection accepted.'),
                $other,
            ),
            'nested'   => $registry->usingTables(
                true,
                fn () => $registry->usingTables(
                    false,
                    fn () => $this->fail('Wrong nested connection accepted.'),
                    $other,
                ),
                $connection,
            ),
        };
    }

    public static function connectionOperations(): iterable
    {
        foreach (['register', 'resolve', 'context', 'nested'] as $operation) {
            yield [$operation];
        }
    }

    #[Test]
    public function backendRejectsTablesFromAnotherConnectionBeforeOpening(): void
    {
        $registry = new SandboxModelRegistry();
        $registry->registerTables(
            $this->createStub(Connection::class),
            new SandboxTable('first', ['id']),
        );
        $this->expectException(SandboxException::class);
        $this->expectExceptionMessage('Registered tables must use the sandbox context connection.');
        (new EloquentSandboxBackend($registry))->open(1);
    }

    #[Test]
    #[DataProvider('registrationOrders')]
    public function registrationDoesNotConstructModelsInEitherOrder(bool $modelFirst): void
    {
        $registry = new SandboxModelRegistry();
        $connection = DB::connection();
        RegistryTableModel::$instances = 0;

        if ($modelFirst) {
            $registry->register(RegistryTableModel::class);
        }
        $registry->registerTables(
            $connection,
            new SandboxTable('first', ['id']),
            new SandboxTable('second', ['id']),
        );
        if (! $modelFirst) {
            $registry->register(RegistryTableModel::class);
        }
        $registry->registerTables($connection, new SandboxTable('third', ['id']));

        $this->assertSame(0, RegistryTableModel::$instances);

        // Exclude Eloquent's own model boot from the connection check.
        new RegistryTableModel();
        RegistryTableModel::$instances = 0;
        $registry->ensureAllConnections($connection);
        $registry->resolveTable('first', $connection, true);
        $this->assertSame(1, RegistryTableModel::$instances);
    }

    #[Test]
    public function aLaterTableIsCheckedBeforeResolvingAPivot(): void
    {
        $registry = new SandboxModelRegistry();
        $connection = DB::connection();
        $registry->register(RegistryTableModel::class);
        $registry->registerTables($connection, new SandboxTable('first', ['id']));
        $registry->resolveTable('first', $connection, true);

        $registry->registerTables(
            $connection,
            new SandboxTable('second', ['id'], sandboxTable: 'registry_items_sb'),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A sandbox table is already represented by a model: second');
        $registry->resolveTable('second', $connection, true);
    }

    #[Test]
    public function aLaterModelIsCheckedBeforeSwitchingTables(): void
    {
        $registry = new SandboxModelRegistry();
        $registry->registerTables(DB::connection(), new SandboxTable('registry_items_sb', ['id']));
        $registry->usingTables(false, fn () => null);

        $registry->register(RegistryTableModel::class);

        $this->expectException(InvalidArgumentException::class);
        $registry->useSandbox();
    }

    #[Test]
    #[DataProvider('registrationOrders')]
    public function aSharedActiveNameBlocksSynchronizationBeforeAnyCopy(bool $modelFirst): void
    {
        $registry = new SandboxModelRegistry();
        $table = new SandboxTable('registry_items', ['id'], sandboxTable: 'different_draft');
        if ($modelFirst) {
            $registry->register(RegistryTableModel::class);
            $registry->registerTables(DB::connection(), $table);
        } else {
            $registry->registerTables(DB::connection(), $table);
            $registry->register(RegistryTableModel::class);
        }

        try {
            $registry->resetSandbox();
            $this->fail('Reset accepted conflicting tables.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('A sandbox table is already represented by a model: registry_items', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A sandbox table is already represented by a model: registry_items');
        $registry->applySandbox();
    }

    #[Test]
    #[DataProvider('registrationOrders')]
    public function modelsCannotEnterAContextOnAnotherConnection(bool $modelFirst): void
    {
        $registry = new SandboxModelRegistry();
        if ($modelFirst) {
            $registry->register(RegistryTableModel::class);
        }
        $this->expectException(SandboxException::class);
        $this->expectExceptionMessage('must use the sandbox context connection.');
        $registry->usingTables(true, function () use ($registry, $modelFirst): void {
            if ($modelFirst) {
                $this->fail('Model entered a context on another connection.');
            }
            $registry->register(RegistryTableModel::class);
        }, $this->createStub(Connection::class));
    }

    public static function registrationOrders(): iterable
    {
        yield [true];
        yield [false];
    }
}

class RegistryTableModel extends Model
{
    use HasSandbox;

    public static int $instances = 0;

    protected $table = 'registry_items';

    public function __construct(array $attributes = [])
    {
        self::$instances++;

        parent::__construct($attributes);
    }
}
