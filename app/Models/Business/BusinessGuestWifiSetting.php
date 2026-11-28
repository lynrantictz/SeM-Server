<?php

namespace App\Models\Business;

use App\Models\BaseModel;

class BusinessGuestWifiSetting extends BaseModel
{
    protected $fillable = ['business_id', 'section_id', 'scope', 'ssid', 'password', 'is_active', 'copy_count'];

    protected $hidden = ['password', 'created_at', 'updated_at'];

    protected $auditExclude = ['password'];

    protected $casts = [
        'password' => 'encrypted',
        'is_active' => 'boolean',
        'copy_count' => 'integer',
    ];

    public function subsections()
    {
        return $this->belongsToMany(\App\Models\Section\SubSection::class, 'business_guest_wifi_sub_sections', 'guest_wifi_setting_id', 'sub_section_id')->withTimestamps();
    }
}
