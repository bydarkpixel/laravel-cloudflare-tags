<?php

namespace DarkPixel\CloudflareTags;

use DarkPixel\CloudflareTags\Console\CreatePurgeUrlCommand;
use DarkPixel\CloudflareTags\Console\PurgeTagsCommand;
use DarkPixel\CloudflareTags\Console\RetryPurgesCommand;
use DarkPixel\CloudflareTags\Http\AddCacheTags;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class CloudflareTagsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cloudflare-tags.php', 'cloudflare-tags');

        $this->app->scoped(PageTags::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('cloudflare-tags', AddCacheTags::class);

        // It has to run around Laravel's own route middleware: to see the records
        // that route model binding loads and the cookies that the session adds.
        $this->callAfterResolving(
            KernelContract::class,
            fn (Kernel $kernel) => $kernel->prependToMiddlewarePriority(AddCacheTags::class),
        );

        Event::listen(RequestHandled::class, [AddCacheTags::class, 'checkFinishedPage']);

        if (config('cloudflare-tags.purge_path')) {
            $this->loadRoutesFrom(__DIR__.'/../routes/purge.php');
        }

        if ($this->app->runningInConsole()) {
            $this->registerConsole();
        }
    }

    protected function registerConsole(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->publishes([
            __DIR__.'/../config/cloudflare-tags.php' => config_path('cloudflare-tags.php'),
        ], 'cloudflare-tags-config');

        $this->commands([
            CreatePurgeUrlCommand::class,
            PurgeTagsCommand::class,
            RetryPurgesCommand::class,
        ]);
    }
}
