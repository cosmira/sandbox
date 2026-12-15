<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\PHPUnit\PHPUnit120\Rector\Class_\AllowMockObjectsForDataProviderRector;
use RectorLaravel\Set\LaravelSetList;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/config',
        __DIR__.'/src',
        __DIR__.'/tests',
    ])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: false,
        codingStyle: false,
        privatization: true,
    )
    ->withComposerBased(phpunit: true)
    // Keep generated code compatible with the oldest supported Laravel major.
    ->withSets([LaravelSetList::LARAVEL_120])
    ->withParallel(
        timeoutSeconds: 120,
        maxNumberOfProcess: 8,
        jobSize: 20,
    )
    ->withSkip([
        // Keep the suite compatible with PHPUnit 11; this adds a PHPUnit 12-only attribute.
        AllowMockObjectsForDataProviderRector::class,
    ])
    ->withMemoryLimit('3G')
    ->withPhpSets(php82: true);
