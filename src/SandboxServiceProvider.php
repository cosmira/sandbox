<?php

declare(strict_types=1);

namespace Cosmira\Sandbox;

use function class_exists;

use Cosmira\Sandbox\Commands\BenchmarkSyncCommand;
use Cosmira\Sandbox\Commands\CommitSandboxCommand;
use Cosmira\Sandbox\Commands\OpenSandboxCommand;
use Cosmira\Sandbox\Commands\RollbackSandboxCommand;
use Cosmira\Sandbox\Commands\SaveSandboxCommand;
use Cosmira\Sandbox\Commands\StatusSandboxCommand;
use Cosmira\Sandbox\Events\SandboxCommitted;
use Cosmira\Sandbox\Events\SandboxRolledBack;
use Cosmira\Sandbox\Http\Middleware\SandboxMiddleware;
use Cosmira\Sandbox\Support\SandboxModelRegistry;
use DragonCode\Benchmark\Benchmark;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Bootstrap the sandbox package services.
 */
class SandboxServiceProvider extends ServiceProvider
{
    /**
     * Register the package services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sandbox.php', 'sandbox');

        $this->app->scoped(
            Eloquent\TableContext::class,
            static fn () => new Eloquent\TableContext(),
        );
        $this->app->singleton(SandboxModelRegistry::class);
        $this->app->singleton(
            Contracts\SandboxBackend::class,
            Backends\EloquentSandboxBackend::class,
        );
        $this->app->singleton(Sandbox::class, static fn () => new Sandbox());
    }

    /**
     * Bootstrap the package services.
     */
    public function boot(): void
    {
        $this->app['router']->aliasMiddleware(
            'sandbox',
            SandboxMiddleware::class,
        );

        $this->callAfterResolving(HttpKernel::class, static function (Kernel $kernel): void {
            $kernel->addToMiddlewarePriorityBefore(
                SubstituteBindings::class,
                SandboxMiddleware::class,
            );
        });

        Event::listen(
            [SandboxCommitted::class, SandboxRolledBack::class],
            static fn () => app(SandboxModelRegistry::class)->restoreActiveTables(),
        );

        if ($this->app->runningInConsole()) {
            $commands = [
                OpenSandboxCommand::class,
                CommitSandboxCommand::class,
                RollbackSandboxCommand::class,
                SaveSandboxCommand::class,
                StatusSandboxCommand::class,
            ];

            if (class_exists(Benchmark::class)) {
                $commands[] = BenchmarkSyncCommand::class;
            }

            $this->commands($commands);

            $this->publishes([
                __DIR__.'/../config/sandbox.php' => config_path('sandbox.php'),
            ], 'sandbox-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'sandbox-migrations');
        }
    }
}
