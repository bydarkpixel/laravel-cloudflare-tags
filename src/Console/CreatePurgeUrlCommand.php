<?php

namespace DarkPixel\CloudflareTags\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

class CreatePurgeUrlCommand extends Command
{
    protected $signature = 'cloudflare-tags:url
        {type : The kind of record, for example post}
        {--days=365 : How long the address works}';

    protected $description = 'Create a signed address that an external CMS calls after a change';

    public function handle(): int
    {
        if (! Route::has('cloudflare-tags.purge')) {
            $this->error('The address is switched off: purge_path in config/cloudflare-tags.php is empty.');

            return self::FAILURE;
        }

        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($days === false) {
            $this->error('--days has to be a whole number above zero.');

            return self::FAILURE;
        }

        $expiresAt = now()->addDays($days);

        // Signed without the host, so it also works behind a proxy.
        $path = URL::temporarySignedRoute(
            'cloudflare-tags.purge',
            $expiresAt,
            ['type' => $this->argument('type')],
            absolute: false,
        );

        $this->line(url($path));
        $this->info("Works until {$expiresAt->toDateString()}. Send a POST request and add &id=… to purge one record.");

        return self::SUCCESS;
    }
}
