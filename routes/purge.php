<?php

use DarkPixel\CloudflareTags\Http\PurgeController;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\Route;

Route::post(config('cloudflare-tags.purge_path'), PurgeController::class)
    ->middleware(ValidateSignature::relative('id'))
    ->name('cloudflare-tags.purge');
