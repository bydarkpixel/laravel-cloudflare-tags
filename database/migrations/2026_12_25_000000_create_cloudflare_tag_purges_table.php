<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloudflare_tag_purges', function (Blueprint $table) {
            $table->id();
            $table->string('tag');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cloudflare_tag_purges');
    }
};
