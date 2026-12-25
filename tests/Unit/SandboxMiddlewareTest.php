<?php

declare(strict_types=1);

namespace Cosmira\Sandbox\Tests\Unit;

use Cosmira\Sandbox\Enums\SandboxStatus as SandboxStatusEnum;
use Cosmira\Sandbox\Events\SandboxResolvingModels;
use Cosmira\Sandbox\HasSandbox;
use Cosmira\Sandbox\Http\Middleware\SandboxMiddleware;
use Cosmira\Sandbox\Models\SandboxStatus;
use Cosmira\Sandbox\Sandbox;
use Cosmira\Sandbox\Support\SandboxModelRegistry;
use Cosmira\Sandbox\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SandboxMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(SandboxModelRegistry::class)->restoreActiveTables();
        MiddlewareSandboxModelStub::useActive();
    }

    #[Test]
    public function readRequestsKeepModelsOnActiveTablesWhenSandboxIsFree(): void
    {
        SandboxStatus::query()->update(['status' => SandboxStatusEnum::Free]);
        Event::fake([SandboxResolvingModels::class]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories', 'GET');

        $middleware->handle($request, function (): string {
            $this->assertFalse(MiddlewareSandboxModelStub::isUsingSandbox());

            return 'response';
        });

        $this->assertFalse(MiddlewareSandboxModelStub::isUsingSandbox());
        Event::assertNotDispatched(SandboxResolvingModels::class);
    }

    #[Test]
    public function readRequestsUseSandboxTablesWhenSandboxIsActive(): void
    {
        SandboxStatus::query()->update(['status' => SandboxStatusEnum::Locked, 'user_id' => 1]);

        Event::listen(SandboxResolvingModels::class, function (
            SandboxResolvingModels $event,
        ): void {
            $event->models(MiddlewareSandboxModelStub::class);
        });

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories', 'GET');
        $request->setUserResolver(fn () => new StringIdentifierUserStub('1'));

        $middleware->handle($request, function (): string {
            $this->assertTrue(MiddlewareSandboxModelStub::isUsingSandbox());

            return 'response';
        });

        $this->assertFalse(MiddlewareSandboxModelStub::isUsingSandbox());
    }

    #[Test]
    public function readRequestsResolveSandboxModelsWhenSandboxIsActive(): void
    {
        SandboxStatus::query()->update(['status' => SandboxStatusEnum::Saved]);
        Event::fake([SandboxResolvingModels::class]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories', 'GET');
        $request->setUserResolver(fn () => new StringIdentifierUserStub('1'));

        $middleware->handle($request, fn (): string => 'response');

        Event::assertDispatched(SandboxResolvingModels::class);
    }

    #[Test]
    public function aDraftRequestSelectsTheSharedRegistryOnce(): void
    {
        SandboxStatus::query()->update(['status' => SandboxStatusEnum::Saved]);
        $registry = new TrackingSandboxMiddlewareRegistry();
        $registry->register(MiddlewareSandboxModelStub::class);
        $middleware = new SandboxMiddleware($registry, new Sandbox($registry));
        $request = Request::create('/categories', 'GET');
        $request->setUserResolver(fn () => new StringIdentifierUserStub('1'));

        $middleware->handle($request, function (): void {
            $this->assertTrue(MiddlewareSandboxModelStub::isUsingSandbox());
        });

        $this->assertSame(1, $registry->selections);
        $this->assertSame([], $registry->resolvedModels);
        $this->assertFalse(MiddlewareSandboxModelStub::isUsingSandbox());
    }

    #[Test]
    public function readRequestsUseTheInjectedRegistryWhenSandboxIsActive(): void
    {
        SandboxStatus::query()->update(['status' => SandboxStatusEnum::Saved]);

        $registry = new TrackingSandboxMiddlewareRegistry();
        $middleware = new SandboxMiddleware($registry, sandbox: app(Sandbox::class));
        $request = Request::create('/categories', 'GET');
        $request->setUserResolver(fn () => new StringIdentifierUserStub('1'));

        $middleware->handle($request, fn (): string => 'response');

        $this->assertSame([[]], $registry->resolvedModels);
    }

    #[Test]
    public function writeRequestsRouteModelsThroughSandboxDuringTheRequest(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Locked,
            'user_id' => 1,
        ]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $user = $this->createUser(id: 1);
        $request = Request::create('/categories', 'POST');
        $request->setUserResolver(fn () => $user);

        Event::listen(SandboxResolvingModels::class, function (
            SandboxResolvingModels $event,
        ): void {
            $event->models(MiddlewareSandboxModelStub::class);
        });

        $response = $middleware->handle($request, function (): string {
            $this->assertTrue(MiddlewareSandboxModelStub::isUsingSandbox());

            return 'response';
        });

        $this->assertSame('response', $response);
        $this->assertFalse(MiddlewareSandboxModelStub::isUsingSandbox());
    }

    #[Test]
    public function writeRequestsOpenFreeSandboxForTheCurrentUser(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Free,
            'user_id' => null,
        ]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $user = $this->createUser(id: 1);
        $request = Request::create('/categories', 'POST');
        $request->setUserResolver(fn () => $user);

        Event::listen(SandboxResolvingModels::class, function (
            SandboxResolvingModels $event,
        ): void {
            $event->models(MiddlewareSandboxModelStub::class);
        });

        $response = $middleware->handle($request, function (): string {
            $this->assertTrue(MiddlewareSandboxModelStub::isUsingSandbox());

            return 'response';
        });

        $status = SandboxStatus::first();

        $this->assertSame('response', $response);
        $this->assertTrue($status?->isLocked());
        $this->assertSame('1', (string) $status?->user_id);
    }

    #[Test]
    public function writeRequestsDelegateEditingToTheInjectedSandbox(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Free,
            'user_id' => null,
        ]);

        $sandbox = $this->createMock(Sandbox::class);
        $sandbox->expects($this->once())->method('edit')->with('7', $this->isCallable())
            ->willReturnCallback(fn (string $userId, callable $callback): mixed => $callback());
        $middleware = new SandboxMiddleware(sandbox: $sandbox, models: app(SandboxModelRegistry::class));
        $request = Request::create('/categories', 'POST');
        $request->setUserResolver(fn () => new StringIdentifierUserStub('7'));

        $response = $middleware->handle($request, fn (): string => 'response');

        $this->assertSame('response', $response);
        $this->assertTrue(SandboxStatus::firstOrFail()->isFree());
    }

    #[Test]
    public function writeRequestsOpenFreeSandboxEvenWhenItKeepsAStaleOwner(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Free,
            'user_id' => 5,
        ]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $user = $this->createUser(id: 1);
        $request = Request::create('/categories', 'POST');
        $request->setUserResolver(fn () => $user);

        $response = $middleware->handle($request, fn (): string => 'response');
        $status = SandboxStatus::first();

        $this->assertSame('response', $response);
        $this->assertTrue($status?->isLocked());
        $this->assertSame('1', (string) $status?->user_id);
    }

    #[Test]
    public function writeRequestsReopenSavedDraftsForTheOwner(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Saved,
            'user_id' => 1,
        ]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $user = $this->createUser(id: 1);
        $request = Request::create('/categories', 'PATCH');
        $request->setUserResolver(fn () => $user);

        Event::listen(SandboxResolvingModels::class, function (
            SandboxResolvingModels $event,
        ): void {
            $event->models(MiddlewareSandboxModelStub::class);
        });

        $response = $middleware->handle($request, function (): string {
            $this->assertTrue(MiddlewareSandboxModelStub::isUsingSandbox());

            return 'response';
        });

        $status = SandboxStatus::first();

        $this->assertSame('response', $response);
        $this->assertTrue($status?->isLocked());
        $this->assertSame('1', (string) $status?->user_id);
    }

    #[Test]
    public function writeRequestsResumeSavedDraftsOwnedByAnotherUser(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Saved,
            'user_id' => 1,
        ]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $user = $this->createUser(id: 2);
        $request = Request::create('/categories', 'PATCH');
        $request->setUserResolver(fn () => $user);

        $this->assertSame('response', $middleware->handle($request, fn (): string => 'response'));
        $this->assertTrue(SandboxStatus::first()?->isLockedBy(2));
    }

    #[Test]
    public function writeRequestsAreRejectedForGuestsWhenSandboxIsFree(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Free,
            'user_id' => null,
        ]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories', 'POST');

        try {
            $middleware->handle($request, fn (): string => 'response');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertTrue(SandboxStatus::first()?->isFree());

            return;
        }

        $this->fail('Guest request opened the sandbox.');
    }

    #[Test]
    public function writeRequestsAreAllowedForTheSandboxOwner(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Locked,
            'user_id' => 1,
        ]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories', 'POST');
        $request->setUserResolver(fn () => $this->createUser(id: 1));

        Event::listen(SandboxResolvingModels::class, function (
            SandboxResolvingModels $event,
        ): void {
            $event->models(MiddlewareSandboxModelStub::class);
        });

        $response = $middleware->handle($request, function (): string {
            $this->assertTrue(MiddlewareSandboxModelStub::isUsingSandbox());

            return 'response';
        });

        $this->assertSame('response', $response);
    }

    #[Test]
    public function writeRequestsCompareOwnerIdsByStringValue(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Locked,
            'user_id' => 1,
        ]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories', 'POST');
        $request->setUserResolver(fn () => new StringIdentifierUserStub('1'));

        $response = $middleware->handle($request, fn (): string => 'response');

        $this->assertSame('response', $response);
    }

    #[Test]
    public function writeRequestsAreRejectedForOtherUsers(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Locked,
            'user_id' => 1,
        ]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories', 'POST');
        $request->setUserResolver(fn () => $this->createUser(id: 2));

        Event::listen(SandboxResolvingModels::class, function (
            SandboxResolvingModels $event,
        ): void {
            $event->models(MiddlewareSandboxModelStub::class);
        });

        try {
            $middleware->handle($request, fn (): string => 'response');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertFalse(MiddlewareSandboxModelStub::isUsingSandbox());

            return;
        }

        $this->fail('Request was not rejected.');
    }

    #[Test]
    public function writeRequestsAreRejectedForGuestsWhenSandboxHasAnOwner(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Locked,
            'user_id' => 1,
        ]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories', 'DELETE');

        try {
            $middleware->handle($request, fn (): string => 'response');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertTrue(SandboxStatus::first()?->isLocked());

            return;
        }

        $this->fail('Guest request modified an owned sandbox.');
    }

    #[Test]
    public function writeRequestsAreRejectedWhenTheStatusRowIsMissing(): void
    {
        SandboxStatus::query()->delete();

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories', 'POST');
        $request->setUserResolver(fn () => new StringIdentifierUserStub('1'));

        try {
            $middleware->handle($request, fn (): string => 'response');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());

            return;
        }

        $this->fail('Request modified data without a sandbox status row.');
    }

    #[Test]
    public function writeRequestsKeepPreviousSandboxState(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Locked,
            'user_id' => 1,
        ]);

        MiddlewareSandboxModelStub::useSandbox();

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories/1', 'DELETE');
        $request->setUserResolver(fn () => $this->createUser(id: 1));

        Event::listen(SandboxResolvingModels::class, function (
            SandboxResolvingModels $event,
        ): void {
            $event->models(MiddlewareSandboxModelStub::class);
        });

        $middleware->handle($request, function (): string {
            $this->assertTrue(MiddlewareSandboxModelStub::isUsingSandbox());

            return 'response';
        });

        $this->assertTrue(MiddlewareSandboxModelStub::isUsingSandbox());
    }

    #[Test]
    public function writeRequestsRestoreTablesWhenTheRequestFails(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Locked,
            'user_id' => 1,
        ]);

        $this->expectException(RuntimeException::class);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories/1', 'PATCH');
        $request->setUserResolver(fn () => $this->createUser(id: 1));

        Event::listen(SandboxResolvingModels::class, function (
            SandboxResolvingModels $event,
        ): void {
            $event->models(MiddlewareSandboxModelStub::class);
        });

        try {
            $middleware->handle($request, function (): never {
                throw new RuntimeException('Request failed.');
            });
        } finally {
            $this->assertFalse(MiddlewareSandboxModelStub::isUsingSandbox());
        }
    }

    #[Test]
    public function requestLocalSandboxTableSwitchesAreRestoredBeforeTerminate(): void
    {
        SandboxStatus::query()->update([
            'status'  => SandboxStatusEnum::Locked,
            'user_id' => 1,
        ]);

        $middleware = new SandboxMiddleware(models: app(SandboxModelRegistry::class), sandbox: app(Sandbox::class));
        $request = Request::create('/categories/1', 'PATCH');
        $request->setUserResolver(fn () => $this->createUser(id: 1));

        Event::listen(SandboxResolvingModels::class, function (
            SandboxResolvingModels $event,
        ): void {
            $event->models(MiddlewareSandboxModelStub::class);
        });

        $response = $middleware->handle($request, function (): string {
            $this->assertTrue(MiddlewareSandboxModelStub::isUsingSandbox());

            return 'response';
        });

        $this->assertFalse(MiddlewareSandboxModelStub::isUsingSandbox());

        $middleware->terminate($request, $response);

        $this->assertFalse(MiddlewareSandboxModelStub::isUsingSandbox());
        $this->assertTrue(SandboxStatus::first()?->isLocked());
    }
}

class MiddlewareSandboxModelStub extends Model
{
    use HasSandbox;

    protected $table = 'middleware_items';
}

class TrackingSandboxMiddlewareRegistry extends SandboxModelRegistry
{
    /**
     * The model batches requested by the middleware.
     *
     * @var array<int, array<int, class-string>>
     */
    public array $resolvedModels = [];

    public int $selections = 0;

    public function usingTables(bool $draft, callable $callback, ?ConnectionInterface $connection = null): mixed
    {
        $this->selections++;

        return parent::usingTables($draft, $callback, $connection);
    }

    public function useSandbox(string ...$models): void
    {
        $this->resolvedModels[] = $models;
    }
}

class StringIdentifierUserStub implements Authenticatable
{
    public function __construct(private readonly string $id) {}

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): string
    {
        return $this->id;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }
}
