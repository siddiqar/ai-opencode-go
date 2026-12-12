<?php

declare(strict_types=1);

namespace Siddiqar\AiOpencodeGo\Tests;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Laravel\Ai\AiServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Siddiqar\AiOpencodeGo\AiOpencodeGoServiceProvider;

abstract class TestCase extends Orchestra
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            AiServiceProvider::class,
            AiOpencodeGoServiceProvider::class,
        ];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('ai.default', 'opencode-go-1');
        $app['config']->set('opencode-go.models_cache_store', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Cache::store('array')->flush();
    }
}
