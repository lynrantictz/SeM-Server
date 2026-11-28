<?php

namespace App\Services\Business;

use App\Models\Business\Business;
use App\Models\Business\BusinessGuestWifiSetting;
use App\Models\Section\ServicePoint;
use Illuminate\Support\Collection;

class GuestWifiResolver
{
    /** @return Collection<int, array{id: int, ssid: string, password: string}> */
    public function forServicePoint(Business $business, ServicePoint $servicePoint): Collection
    {
        if ($servicePoint->business_id !== $business->id || ! $servicePoint->is_active) {
            return collect();
        }

        if ($servicePoint->sub_section_id) {
            $subsectionNetworks = BusinessGuestWifiSetting::query()
                ->where('business_id', $business->id)
                ->where('is_active', true)
                ->where('scope', 'subsections')
                ->whereHas('subsections', fn ($query) => $query->whereKey($servicePoint->sub_section_id))
                ->orderBy('id')
                ->get(['id', 'ssid', 'password']);

            if ($subsectionNetworks->isNotEmpty()) {
                return $this->publicCredentials($subsectionNetworks);
            }
        }

        if ($servicePoint->section_id) {
            $sectionNetworks = BusinessGuestWifiSetting::query()
                ->where('business_id', $business->id)
                ->where('is_active', true)
                ->where('scope', 'section')
                ->where('section_id', $servicePoint->section_id)
                ->orderBy('id')
                ->get(['id', 'ssid', 'password']);

            if ($sectionNetworks->isNotEmpty()) {
                return $this->publicCredentials($sectionNetworks);
            }
        }

        $businessNetworks = BusinessGuestWifiSetting::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->where('scope', 'business')
            ->orderBy('id')
            ->get(['id', 'ssid', 'password']);

        return $this->publicCredentials($businessNetworks);
    }

    private function publicCredentials(Collection $networks): Collection
    {
        return $networks
            ->filter(fn (BusinessGuestWifiSetting $setting) => filled($setting->ssid) && filled($setting->password))
            ->map(fn (BusinessGuestWifiSetting $setting) => ['id' => $setting->id, 'ssid' => $setting->ssid, 'password' => $setting->password])
            ->values();
    }
}
