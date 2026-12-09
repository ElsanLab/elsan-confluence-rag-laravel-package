<?php

namespace Elsan\ConfluenceRag\Models;

use Illuminate\Database\Eloquent\Model;

class ConfluenceChunk extends Model
{
    protected $table = 'confluenceChunk';

    const CREATED_AT = 'createdAt';

    const UPDATED_AT = 'updatedAt';

    public static $snakeAttributes = false;

    protected $fillable = [
        'pageId',
        'pageTitle',
        'spaceKey',
        'content',
        'pageUrl',
        'chunkIndex',
        'confluenceUpdatedAt',
    ];

    protected $casts = [
        'confluenceUpdatedAt' => 'datetime',
        'chunkIndex' => 'integer',
        'createdAt' => 'datetime',
        'updatedAt' => 'datetime',
    ];
}
