<?php

namespace DarkPixel\CloudflareTags\Tests\Fixtures;

use DarkPixel\CloudflareTags\Concerns\HasCacheTags;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $title
 * @property int $views
 */
class Post extends Model
{
    use HasCacheTags;
    use SoftDeletes;

    protected $guarded = [];
}
