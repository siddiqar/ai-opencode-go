<?php

declare(strict_types=1);

namespace Siddiqar\AiOpencodeGo;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Ai;
use Laravel\Ai\Providers\OpenAiCompatibleProvider;

class AiOpencodeGoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/opencode-go.php', 'opencode-go');

        $this->app->scoped(
            OpencodeSessionContext::class,
            static fn (): OpencodeSessionContext => new OpencodeSessionContext,
        );
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/opencode-go.php' => config_path('opencode-go.php'),
            ], 'opencode-go-config');
        }

        Ai::extend(
            OpencodeGoProviderList::DRIVER,
            function (Application $app, array $config): OpenAiCompatibleProvider {
                $events = $app->make(Dispatcher::class);

                return (new OpenAiCompatibleProvider($config, $events))
                    ->useTextGateway(new OpencodeGoGateway($events));
            },
        );
    }
}
