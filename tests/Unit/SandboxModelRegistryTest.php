<?php

declare(strict_types=1);

namespace Cosmira\Sandbox\Tests\Unit;

use Cosmira\Sandbox\Exceptions\SandboxException;
use Cosmira\Sandbox\HasSandbox;
use Cosmira\Sandbox\SandboxTable;
use Cosmira\Sandbox\Support\SandboxModelRegistry;
use Cosmira\Sandbox\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

final class SandboxModelRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        RegistrySandboxModelStub::resetState();
        OtherRegistrySandboxModelStub::resetState();
    }

    #[Test]
    public function legacyModelsWithoutAnActiveTableGetterStillAllowStandaloneTables(): void
    {
        $registry = new SandboxModelRegistry();
        $registry->register(LegacyRegistryModel::class);
        $connection = DB::connection();
        $registry->registerTables($connection, new SandboxTable('links', ['id']));

        $this->assertSame('links_sb', $registry->resolveTable('links', $connection, true));
    }

    #[Test]
    public function nestedReadsSwitchRegisteredAndDynamicallySelectedModelsOnce(): void
    {
        $registry = new SandboxModelRegistry();
        $registry->register(RegistrySandboxModelStub::class, OtherRegistrySandboxModelStub::class);
        $registry->useSandbox(RegistrySandboxModelStub::class, DynamicRegistryModel::class);
        OtherRegistrySandboxModelStub::useSandbox();
        RegistrySandboxModelStub::$activeSelections = 0;

        $registry->usingTables(false, function (): void {
            $this->assertFalse(RegistrySandboxModelStub::isUsingSandbox());
            $this->assertFalse(OtherRegistrySandboxModelStub::isUsingSandbox());
            $this->assertFalse(DynamicRegistryModel::isUsingSandbox());
            $this->assertSame(1, RegistrySandboxModelStub::$activeSelections);
        });

        $this->assertTrue(DynamicRegistryModel::isUsingSandbox());
        $registry->restoreActiveTables();
        OtherRegistrySandboxModelStub::useActive();
    }

    #[Test]
    public function itRegistersModelsOnceInTheGivenOrder(): void
    {
        $registry = new SandboxModelRegistry();

        $registry->register(
            RegistrySandboxModelStub::class,
            OtherRegistrySandboxModelStub::class,
            RegistrySandboxModelStub::class,
        );

        $this->assertSame([
            RegistrySandboxModelStub::class,
            OtherRegistrySandboxModelStub::class,
        ], $registry->all());
    }

    #[Test]
    public function nestedContextsRestoreDynamicallyResolvedModelsAfterFailure(): void
    {
        $registry = new SandboxModelRegistry();
        $registry->usingTables(true, function () use ($registry): void {
            $registry->useSandbox(RegistrySandboxModelStub::class);
            $this->assertTrue(RegistrySandboxModelStub::isUsingSandbox());

            try {
                $registry->usingTables(false, function (): never {
                    $this->assertFalse(RegistrySandboxModelStub::isUsingSandbox());

                    throw new \RuntimeException('nested failure');
                });
            } catch (\RuntimeException) {
                $this->assertTrue(RegistrySandboxModelStub::isUsingSandbox());
            }
        });

        $this->assertFalse(RegistrySandboxModelStub::isUsingSandbox());
        RegistrySandboxModelStub::useSandbox();
        $registry->restoreActiveTables();
        $this->assertTrue(RegistrySandboxModelStub::isUsingSandbox());
        RegistrySandboxModelStub::useActive();
    }

    #[Test]
    public function itSwitchesRegisteredModelsAndRestoresOnlyRememberedModels(): void
    {
        $registry = new SandboxModelRegistry();
        $registry->register(RegistrySandboxModelStub::class);

        $registry->useSandbox();

        $this->assertTrue(RegistrySandboxModelStub::$usingSandboxTable);
        $this->assertFalse(OtherRegistrySandboxModelStub::$usingSandboxTable);

        $registry->restoreActiveTables();

        $this->assertFalse(RegistrySandboxModelStub::$usingSandboxTable);
        $this->assertFalse(OtherRegistrySandboxModelStub::$usingSandboxTable);
    }

    #[Test]
    public function itSyncsRegisteredModelsInBothDirections(): void
    {
        $registry = new SandboxModelRegistry();
        $registry->register(RegistrySandboxModelStub::class);

        $registry->resetSandbox();
        $registry->applySandbox();

        $this->assertSame(1, RegistrySandboxModelStub::$resetSandboxCalls);
        $this->assertSame(1, RegistrySandboxModelStub::$applySandboxCalls);
        $this->assertSame(0, OtherRegistrySandboxModelStub::$resetSandboxCalls);
        $this->assertSame(0, OtherRegistrySandboxModelStub::$applySandboxCalls);
    }

    #[Test]
    public function itRejectsModelsWithoutTheTableSwitchingApi(): void
    {
        $registry = new SandboxModelRegistry();

        $this->expectException(SandboxException::class);
        $this->expectExceptionCode(SandboxException::CODE_MODEL_NOT_REGISTERED);

        $registry->register(RegistryModelWithoutSwitchingApiStub::class);
    }

    #[Test]
    public function itRejectsModelsWithoutTheSyncApi(): void
    {
        $registry = new SandboxModelRegistry();

        $this->expectException(SandboxException::class);
        $this->expectExceptionCode(SandboxException::CODE_MODEL_NOT_REGISTERED);

        $registry->register(RegistryModelWithoutSyncApiStub::class);
    }

    #[Test]
    public function itRejectsModelsWithoutTheActiveSyncApi(): void
    {
        $registry = new SandboxModelRegistry();

        $this->expectException(SandboxException::class);
        $this->expectExceptionCode(SandboxException::CODE_MODEL_NOT_REGISTERED);

        $registry->register(RegistryModelWithoutActiveSyncApiStub::class);
    }

    #[Test]
    public function itRejectsNonModelClassesEvenWhenTheyExposeSandboxMethods(): void
    {
        $registry = new SandboxModelRegistry();

        $this->expectException(SandboxException::class);
        $this->expectExceptionCode(SandboxException::CODE_MODEL_NOT_REGISTERED);

        $registry->register(RegistryNonModelSandboxApiStub::class);
    }
}

class RegistrySandboxModelStub extends Model
{
    use HasSandbox;

    public static bool $usingSandboxTable = false;

    public static int $activeSelections = 0;

    public static int $resetSandboxCalls = 0;

    public static int $applySandboxCalls = 0;

    public static function resetState(): void
    {
        static::$usingSandboxTable = false;
        static::$resetSandboxCalls = 0;
        static::$applySandboxCalls = 0;
    }

    public static function isUsingSandbox(): bool
    {
        return static::$usingSandboxTable;
    }

    public static function useSandbox(): void
    {
        static::$usingSandboxTable = true;
    }

    public static function useActive(): void
    {
        static::$activeSelections++;
        static::$usingSandboxTable = false;
    }

    public static function resetSandbox(): void
    {
        static::$resetSandboxCalls++;
    }

    public static function applySandbox(): void
    {
        static::$applySandboxCalls++;
    }
}

class OtherRegistrySandboxModelStub extends RegistrySandboxModelStub
{
    public static bool $usingSandboxTable = false;

    public static int $activeSelections = 0;

    public static int $resetSandboxCalls = 0;

    public static int $applySandboxCalls = 0;
}

class RegistryModelWithoutSwitchingApiStub extends Model
{
    public static function resetSandbox(): void {}

    public static function applySandbox(): void {}
}

class RegistryModelWithoutSyncApiStub extends Model
{
    public static function isUsingSandbox(): bool
    {
        return false;
    }

    public static function useSandbox(): void {}

    public static function useActive(): void {}
}

class RegistryModelWithoutActiveSyncApiStub extends Model
{
    public static function isUsingSandbox(): bool
    {
        return false;
    }

    public static function useSandbox(): void {}

    public static function useActive(): void {}

    public static function resetSandbox(): void {}
}

class RegistryNonModelSandboxApiStub
{
    public static function isUsingSandbox(): bool
    {
        return false;
    }

    public static function useSandbox(): void {}

    public static function useActive(): void {}

    public static function resetSandbox(): void {}

    public static function applySandbox(): void {}
}

class LegacyRegistryModel extends RegistryModelWithoutActiveSyncApiStub
{
    public static function applySandbox(): void {}

    public function getSandboxTable(): string
    {
        return 'legacy_sb';
    }
}

class DynamicRegistryModel extends Model
{
    use HasSandbox;
}
