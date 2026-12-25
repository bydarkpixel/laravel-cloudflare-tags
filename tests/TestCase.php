<?php

namespace DarkPixel\CloudflareTags\Tests;

use DarkPixel\CloudflareTags\CloudflareTagsServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as TestbenchTestCase;

abstract class TestCase extends TestbenchTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->integer('views')->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        $this->artisan('migrate')->run();
    }

    protected function getPackageProviders($app): array
    {
        return [CloudflareTagsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'cache.default' => 'array',
            'database.default' => 'testing',
            'cloudflare-tags.enabled' => true,
            'cloudflare-tags.zone_id' => 'zone',
            'cloudflare-tags.api_token' => 'token',
        ]);
    }
}
