<?php

use App\Models\Auth\User;
use App\Models\Business\Business;
use App\Models\Business\BusinessGuestWifiSetting;
use App\Models\Business\OrderingChannel;
use App\Models\Business\Vendor;
use App\Models\Location\City;
use App\Models\Location\Country;
use App\Models\Location\District;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    $country = Country::create(['name' => 'Tanzania', 'iso2' => 'TZ', 'iso3' => 'TZA', 'currency' => 'TZS', 'phone_code' => '255', 'flag' => 'flags/tz.jpg']);
    $city = City::create(['country_id' => $country->id, 'name' => 'Dar es Salaam']);
    $district = District::create(['city_id' => $city->id, 'name' => 'Kinondoni']);
    DB::table('business_types')->insert(['name' => 'Restaurant']);
    $vendor = Vendor::create(['country_id' => $country->id, 'name' => 'Wi-Fi vendor', 'email' => 'wifi-vendor@example.test']);
    $this->business = Business::create([
        'vendor_id' => $vendor->id,
        'district_id' => $district->id,
        'business_type_id' => 1,
        'name' => 'Wi-Fi restaurant',
        'location' => 'Dar es Salaam',
        'order_prefix' => Str::random(8),
        'code_prefix' => Str::random(8),
    ]);
    $this->manager = User::create(['name' => 'Business manager', 'email' => 'wifi-manager@example.test', 'password' => 'Example@2026', 'type' => 'business', 'is_active' => true]);
    $this->manager->businesses()->attach($this->business->id, ['business_role' => 'business_manager', 'title' => 'Manager', 'is_active' => true]);
});

it('stores guest Wi-Fi encrypted and returns only write-only status to the business portal', function () {
    $url = '/v1/businesses/'.$this->business->uuid.'/guest-wifi';

    $this->actingAs($this->manager, 'api')
        ->putJson($url, ['networks' => [['ssid' => 'Wafa Guest', 'password' => 'DarGuest-2026', 'scope' => 'business', 'section_id' => null, 'subsection_ids' => []]]])
        ->assertOk()
        ->assertJsonPath('data.guest_wifi.0.ssid', 'Wafa Guest')
        ->assertJsonPath('data.guest_wifi.0.scope', 'business')
        ->assertJsonPath('data.guest_wifi.0.password_configured', true)
        ->assertJsonPath('data.guest_wifi.0.is_active', true)
        ->assertJsonPath('data.guest_wifi.0.copy_count', 0)
        ->assertJsonMissingPath('data.guest_wifi.password')
        ->assertJsonMissing(['password' => 'DarGuest-2026']);

    $setting = BusinessGuestWifiSetting::query()->where('business_id', $this->business->id)->firstOrFail();
    expect($setting->getRawOriginal('password'))->not->toBe('DarGuest-2026')
        ->and($setting->password)->toBe('DarGuest-2026');

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.guest_wifi.0.ssid', 'Wafa Guest')
        ->assertJsonPath('data.guest_wifi.0.password_configured', true)
        ->assertJsonMissingPath('data.guest_wifi.password');

    $this->putJson($url, ['networks' => [['id' => $setting->id, 'ssid' => 'Wafa Guest 5G', 'password' => null, 'scope' => 'business', 'section_id' => null, 'subsection_ids' => []]]])
        ->assertOk()
        ->assertJsonPath('data.guest_wifi.0.ssid', 'Wafa Guest 5G')
        ->assertJsonPath('data.guest_wifi.0.password_configured', true);
    expect($setting->fresh()->password)->toBe('DarGuest-2026');

    $this->putJson($url, ['networks' => [['id' => $setting->id, 'ssid' => 'Wafa Guest 5G', 'scope' => 'business', 'section_id' => null, 'subsection_ids' => [], 'is_active' => false]]])
        ->assertOk()->assertJsonPath('data.guest_wifi.0.is_active', false);
    expect($setting->fresh()->password)->toBe('DarGuest-2026');

    $this->putJson($url, ['networks' => []])->assertOk()->assertJsonPath('data.guest_wifi', []);
    expect(BusinessGuestWifiSetting::query()->where('business_id', $this->business->id)->exists())->toBeFalse();
});

it('allows authorized Operations staff to manage the same Wi-Fi record without retrieving its password', function () {
    Permission::findOrCreate('operations.businesses.view', 'api');
    Permission::findOrCreate('operations.businesses.manage', 'api');
    $operations = User::create(['name' => 'Operations admin', 'email' => 'wifi-ops@example.test', 'password' => 'Example@2026', 'type' => 'paperstic', 'is_active' => true]);
    $operations->givePermissionTo(['operations.businesses.view', 'operations.businesses.manage']);
    $url = '/v1/operations/businesses/'.$this->business->uuid.'/guest-wifi';

    $this->actingAs($operations, 'api')
        ->putJson($url, ['networks' => [['ssid' => 'Hotel Guest', 'password' => 'HotelSecret-2026', 'scope' => 'business', 'section_id' => null, 'subsection_ids' => []]]])
        ->assertOk()
        ->assertJsonPath('data.guest_wifi.0.password_configured', true)
        ->assertJsonMissingPath('data.guest_wifi.password');

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.guest_wifi.0.ssid', 'Hotel Guest')
        ->assertJsonMissingPath('data.guest_wifi.password');

    expect(BusinessGuestWifiSetting::query()->where('business_id', $this->business->id)->firstOrFail()->password)
        ->toBe('HotelSecret-2026');
});

it('assigns one network to multiple subsections and validates section ownership', function () {
    $section = \App\Models\Section\Section::query()->create(['business_id' => $this->business->id, 'user_id' => $this->manager->id, 'name' => 'Dining', 'description' => 'Dining section', 'is_active' => true]);
    $first = \App\Models\Section\SubSection::query()->create(['business_id' => $this->business->id, 'user_id' => $this->manager->id, 'section_id' => $section->id, 'name' => 'Hall', 'description' => 'Dining hall', 'is_active' => true]);
    $second = \App\Models\Section\SubSection::query()->create(['business_id' => $this->business->id, 'user_id' => $this->manager->id, 'section_id' => $section->id, 'name' => 'Terrace', 'description' => 'Dining terrace', 'is_active' => true]);
    $url = '/v1/businesses/'.$this->business->uuid.'/guest-wifi';

    $this->actingAs($this->manager, 'api')->putJson($url, ['networks' => [[
        'ssid' => 'Dining Guest', 'password' => 'DiningSecret-2026', 'scope' => 'subsections',
        'section_id' => $section->id, 'subsection_ids' => [$first->id, $second->id],
    ]]])->assertOk()
        ->assertJsonPath('data.guest_wifi.0.scope', 'subsections')
        ->assertJsonCount(2, 'data.guest_wifi.0.subsection_ids');

    $otherSection = \App\Models\Section\Section::query()->create(['business_id' => $this->business->id, 'user_id' => $this->manager->id, 'name' => 'Accommodation', 'description' => 'Accommodation section', 'is_active' => true]);
    $otherSubsection = \App\Models\Section\SubSection::query()->create(['business_id' => $this->business->id, 'user_id' => $this->manager->id, 'section_id' => $otherSection->id, 'name' => 'Room floor', 'description' => 'Accommodation floor', 'is_active' => true]);
    $this->putJson($url, ['networks' => [[
        'ssid' => 'Invalid', 'password' => 'DiningSecret-2026', 'scope' => 'subsections',
        'section_id' => $section->id, 'subsection_ids' => [$otherSubsection->id],
    ]]])->assertUnprocessable();

    expect(BusinessGuestWifiSetting::query()->where('business_id', $this->business->id)->count())->toBe(1)
        ->and(BusinessGuestWifiSetting::query()->where('business_id', $this->business->id)->first()->subsections()->count())->toBe(2);
});

it('resolves Wi-Fi by subsection, then section, then business scope', function () {
    $section = \App\Models\Section\Section::query()->create(['business_id' => $this->business->id, 'user_id' => $this->manager->id, 'name' => 'Dining', 'description' => 'Resolver dining section', 'is_active' => true]);
    $hall = \App\Models\Section\SubSection::query()->create(['business_id' => $this->business->id, 'user_id' => $this->manager->id, 'section_id' => $section->id, 'name' => 'Hall', 'description' => 'Resolver dining hall', 'is_active' => true]);
    $terrace = \App\Models\Section\SubSection::query()->create(['business_id' => $this->business->id, 'user_id' => $this->manager->id, 'section_id' => $section->id, 'name' => 'Terrace', 'description' => 'Resolver dining terrace', 'is_active' => true]);
    $otherSection = \App\Models\Section\Section::query()->create(['business_id' => $this->business->id, 'user_id' => $this->manager->id, 'name' => 'Accommodation', 'description' => 'Resolver accommodation section', 'is_active' => true]);

    $this->business->guestWifiSettings()->create(['ssid' => 'Business Wi-Fi', 'password' => 'BusinessSecret', 'scope' => 'business']);
    $this->business->guestWifiSettings()->create(['ssid' => 'Dining Wi-Fi', 'password' => 'DiningSecret', 'scope' => 'section', 'section_id' => $section->id]);
    $subsectionNetwork = $this->business->guestWifiSettings()->create(['ssid' => 'Hall Wi-Fi', 'password' => 'HallSecret', 'scope' => 'subsections', 'section_id' => $section->id]);
    $subsectionNetwork->subsections()->sync([$hall->id]);

    $resolver = app(\App\Services\Business\GuestWifiResolver::class);
    $hallPoint = new \App\Models\Section\ServicePoint(['business_id' => $this->business->id, 'section_id' => $section->id, 'sub_section_id' => $hall->id, 'is_active' => true]);
    $terracePoint = new \App\Models\Section\ServicePoint(['business_id' => $this->business->id, 'section_id' => $section->id, 'sub_section_id' => $terrace->id, 'is_active' => true]);
    $directSectionPoint = new \App\Models\Section\ServicePoint(['business_id' => $this->business->id, 'section_id' => $section->id, 'is_active' => true]);
    $otherSectionPoint = new \App\Models\Section\ServicePoint(['business_id' => $this->business->id, 'section_id' => $otherSection->id, 'is_active' => true]);

    expect($resolver->forServicePoint($this->business, $hallPoint)->pluck('ssid')->all())->toBe(['Hall Wi-Fi'])
        ->and($resolver->forServicePoint($this->business, $terracePoint)->pluck('ssid')->all())->toBe(['Dining Wi-Fi'])
        ->and($resolver->forServicePoint($this->business, $directSectionPoint)->pluck('ssid')->all())->toBe(['Dining Wi-Fi'])
        ->and($resolver->forServicePoint($this->business, $otherSectionPoint)->pluck('ssid')->all())->toBe(['Business Wi-Fi']);
});

it('omits the system-managed Online area from Wi-Fi settings and rejects assignments to it', function () {
    $onlineSection = \App\Models\Section\Section::query()->create(['business_id' => $this->business->id, 'user_id' => $this->manager->id, 'name' => 'Online', 'description' => 'System online section', 'is_active' => true, 'is_system_managed' => true]);
    $url = '/v1/businesses/'.$this->business->uuid.'/guest-wifi';

    $this->actingAs($this->manager, 'api')->getJson($url)->assertOk()->assertJsonMissing(['name' => 'Online']);
    $this->putJson($url, ['networks' => [[
        'ssid' => 'Online Wi-Fi', 'password' => 'OnlineSecret', 'scope' => 'section',
        'section_id' => $onlineSection->id, 'subsection_ids' => [],
    ]]])->assertUnprocessable();

    expect(BusinessGuestWifiSetting::query()->where('business_id', $this->business->id)->exists())->toBeFalse();
});

it('records successful guest password copies for active Wi-Fi on a dine-in QR', function () {
    $this->business->update(['is_active' => true]);
    $channel = OrderingChannel::query()->firstOrCreate(['slug' => 'dine_in'], ['name' => 'Dine-in', 'is_active' => true]);
    $this->business->orderingChannels()->syncWithoutDetaching([$channel->id => ['is_enabled' => true]]);
    $section = \App\Models\Section\Section::query()->create(['business_id' => $this->business->id, 'user_id' => $this->manager->id, 'name' => 'Copy test dining', 'description' => 'Wi-Fi copy test section', 'is_active' => true]);
    $point = \App\Models\Section\ServicePoint::query()->create(['business_id' => $this->business->id, 'section_id' => $section->id, 'type' => 'table', 'label' => '1', 'display_name' => 'Table 1', 'is_active' => true]);
    $point->orderingChannels()->sync([$channel->id]);
    $code = $point->codes()->create(['code' => 'WIFICOPY', 'is_active' => true]);
    $network = $this->business->guestWifiSettings()->create(['ssid' => 'Dining Wi-Fi', 'password' => 'DiningSecret', 'scope' => 'business']);

    $this->postJson('/v1/menu/guest-wifi/copied', ['code' => $code->code, 'network_id' => $network->id])
        ->assertOk()->assertJsonPath('data.copy_count', 1);
    $this->postJson('/v1/menu/guest-wifi/copied', ['code' => $code->code, 'network_id' => $network->id])
        ->assertOk()->assertJsonPath('data.copy_count', 2);

    $network->update(['is_active' => false]);
    $this->postJson('/v1/menu/guest-wifi/copied', ['code' => $code->code, 'network_id' => $network->id])->assertNotFound();
    expect($network->fresh()->copy_count)->toBe(2);
});

it('denies an unrelated business user access to guest Wi-Fi settings', function () {
    $otherVendor = Vendor::create(['country_id' => $this->business->vendor->country_id, 'name' => 'Other vendor', 'email' => 'other-wifi-vendor@example.test']);
    $other = User::create(['name' => 'Other manager', 'email' => 'other-wifi-manager@example.test', 'password' => 'Example@2026', 'type' => 'business', 'is_active' => true]);
    $otherBusiness = $this->business->replicate(['uuid']);
    $otherBusiness->vendor_id = $otherVendor->id;
    $otherBusiness->order_prefix = Str::random(8);
    $otherBusiness->code_prefix = Str::random(8);
    $otherBusiness->save();
    $other->businesses()->attach($otherBusiness->id, ['business_role' => 'business_manager', 'title' => 'Manager', 'is_active' => true]);

    $this->actingAs($other, 'api')
        ->getJson('/v1/businesses/'.$this->business->uuid.'/guest-wifi')
        ->assertForbidden();
});
