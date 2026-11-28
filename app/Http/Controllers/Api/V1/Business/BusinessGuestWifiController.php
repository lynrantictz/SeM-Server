<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\BaseController;
use App\Models\Business\Business;
use App\Models\Business\BusinessGuestWifiSetting;
use App\Models\Section\Section;
use App\Models\Section\SubSection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class BusinessGuestWifiController extends BaseController
{
    public function show(Business $business)
    {
        $this->authorizeBusinessProfile($business);

        return $this->sendResponse($this->settingsPayload($business), 'Guest Wi-Fi settings retrieved successfully.');
    }

    public function update(Request $request, Business $business)
    {
        $this->authorizeBusinessProfile($business);
        abort_unless(
            app(\App\Services\Business\BusinessProfileAccess::class)->permissions($business)['can_update_profile'],
            Response::HTTP_FORBIDDEN,
            'You do not have permission to update this business profile.',
        );

        return $this->saveSettings($request, $business);
    }

    public function operationsShow(string $uuid)
    {
        abort_unless(auth()->user()?->can('operations.businesses.view'), Response::HTTP_FORBIDDEN, 'You do not have permission to view this business.');
        $business = Business::query()->where('uuid', $uuid)->firstOrFail();

        return $this->sendResponse($this->settingsPayload($business), 'Guest Wi-Fi settings retrieved successfully.');
    }

    public function operationsUpdate(Request $request, string $uuid)
    {
        abort_unless(auth()->user()?->can('operations.businesses.manage'), Response::HTTP_FORBIDDEN, 'You do not have permission to manage business Wi-Fi settings.');
        $business = Business::query()->where('uuid', $uuid)->firstOrFail();

        return $this->saveSettings($request, $business);
    }

    private function saveSettings(Request $request, Business $business)
    {
        $validated = $request->validate([
            'networks' => ['present', 'array', 'max:100'],
            'networks.*.id' => ['nullable', 'integer'],
            'networks.*.ssid' => ['required', 'string', 'max:32'],
            'networks.*.password' => ['nullable', 'string', 'max:63'],
            'networks.*.is_active' => ['sometimes', 'boolean'],
            'networks.*.scope' => ['required', 'in:business,section,subsections'],
            'networks.*.section_id' => ['nullable', 'integer'],
            'networks.*.subsection_ids' => ['sometimes', 'array', 'max:100'],
            'networks.*.subsection_ids.*' => ['integer'],
        ]);

        DB::transaction(function () use ($business, $validated): void {
            $lockedBusiness = Business::query()->lockForUpdate()->findOrFail($business->id);
            $existing = $lockedBusiness->guestWifiSettings()->lockForUpdate()->get()->keyBy('id');
            $retainedIds = [];

            foreach ($validated['networks'] as $index => $network) {
                $scope = $network['scope'];
                $sectionId = $network['section_id'] ?? null;
                $subsectionIds = array_values(array_unique($network['subsection_ids'] ?? []));

                if ($scope === 'business') {
                    $sectionId = null;
                    $subsectionIds = [];
                } else {
                    $section = Section::query()
                        ->where('business_id', $lockedBusiness->id)
                        ->where('is_active', true)
                        ->where('is_system_managed', false)
                        ->whereKey($sectionId)
                        ->first();
                    if (! $section) {
                        throw ValidationException::withMessages(["networks.$index.section_id" => 'Choose an active section from this business.']);
                    }
                    if ($scope === 'section') {
                        $subsectionIds = [];
                    } elseif ($subsectionIds === []) {
                        throw ValidationException::withMessages(["networks.$index.subsection_ids" => 'Choose at least one active subsection.']);
                    }
                }

                if ($scope === 'subsections' && $subsectionIds !== []) {
                    $validSubsectionIds = SubSection::query()
                        ->where('business_id', $lockedBusiness->id)
                        ->where('section_id', $sectionId)
                        ->where('is_active', true)
                        ->where('is_system_managed', false)
                        ->whereIn('id', $subsectionIds)
                        ->pluck('id')->map(fn ($id) => (int) $id)->all();
                    sort($validSubsectionIds);
                    $expectedIds = $subsectionIds;
                    sort($expectedIds);
                    if ($validSubsectionIds !== $expectedIds) {
                        throw ValidationException::withMessages(["networks.$index.subsection_ids" => 'Choose active subsections that belong to the selected section.']);
                    }
                }

                $id = $network['id'] ?? null;
                if ($id !== null && ! $existing->has($id)) {
                    throw ValidationException::withMessages(["networks.$index.id" => 'This Wi-Fi network does not belong to the selected business.']);
                }
                $record = $id !== null ? $existing->get($id) : new BusinessGuestWifiSetting(['business_id' => $lockedBusiness->id]);
                $attributes = [
                    'ssid' => trim($network['ssid']),
                    'scope' => $scope,
                    'section_id' => $sectionId,
                    'is_active' => $network['is_active'] ?? ($record->exists ? $record->is_active : true),
                ];
                if (filled($network['password'] ?? null)) {
                    $attributes['password'] = $network['password'];
                } elseif (! $record->exists) {
                    throw ValidationException::withMessages(["networks.$index.password" => 'Enter a password for each new Wi-Fi network.']);
                }
                $record->fill($attributes);
                $record->save();
                $record->subsections()->sync($scope === 'subsections' ? $subsectionIds : []);
                $retainedIds[] = $record->id;
            }

            $lockedBusiness->guestWifiSettings()->whereNotIn('id', $retainedIds ?: [0])->delete();
        });

        return $this->sendResponse($this->settingsPayload($business->fresh()), 'Guest Wi-Fi settings updated successfully.');
    }

    private function settingsPayload(Business $business): array
    {
        $networks = $business->guestWifiSettings()
            ->with('subsections:id,uuid,section_id,name')
            ->orderBy('id')
            ->get()
            ->map(fn (BusinessGuestWifiSetting $setting) => [
                'id' => $setting->id,
                'ssid' => $setting->ssid,
                'password_configured' => filled($setting->password),
                'is_active' => $setting->is_active,
                'copy_count' => $setting->copy_count,
                'scope' => $setting->scope ?: 'business',
                'section_id' => $setting->section_id,
                'subsection_ids' => $setting->subsections->pluck('id')->map(fn ($id) => (int) $id)->values(),
            ])->values();
        $sections = Section::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->where('is_system_managed', false)
            ->with(['subs' => fn ($query) => $query->where('is_active', true)->where('is_system_managed', false)->orderBy('name')->select(['id', 'uuid', 'section_id', 'name'])])
            ->orderBy('name')
            ->get(['id', 'uuid', 'name']);

        return ['guest_wifi' => $networks, 'sections' => $sections];
    }

    private function authorizeBusinessProfile(Business $business): void
    {
        abort_unless(auth()->user()?->is_active, Response::HTTP_FORBIDDEN, 'Your account is disabled.');
        abort_unless(
            app(\App\Services\Business\BusinessProfileAccess::class)->permissions($business)['can_view_profile'],
            Response::HTTP_FORBIDDEN,
            'You do not have permission to view this business profile.',
        );
    }
}
