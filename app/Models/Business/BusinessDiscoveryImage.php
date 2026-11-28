<?php

namespace App\Models\Business;

use App\Models\BaseModel;
use Illuminate\Support\Facades\Storage;

class BusinessDiscoveryImage extends BaseModel
{
    protected $fillable = [
        'business_id',
        'disk',
        'path',
        'mime_type',
        'sort_order',
    ];

    protected $appends = ['url'];

    protected $casts = [
        'sort_order' => 'integer',
    ];

    public function getUrlAttribute(): ?string
    {
        if (! $this->disk || ! $this->path) {
            return null;
        }

        return Storage::disk($this->disk)->url($this->path);
    }
}
