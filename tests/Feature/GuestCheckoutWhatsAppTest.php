<?php

use App\Jobs\WhatsApp\SendOrderCheckoutVerificationWhatsApp;
use App\Models\Business\Business;
use App\Models\Business\BusinessPaymentMethod;
use App\Models\Business\OrderingChannel;
use App\Models\Business\Vendor;
use App\Models\Location\City;
use App\Models\Location\Country;
use App\Models\Location\District;
use App\Models\Menu\Category;
use App\Models\Menu\Item;
use App\Models\Order\OrderCheckoutVerification;
use App\Models\Payment\PaymentMethod;
use App\Models\Section\Code;
use App\Models\Section\Section;
use App\Services\WhatsApp\WhatsAppMessagingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

it('sends the checkout code through the local WhatsApp driver and completes an order on SQLite', function () {
    config(['whatsapp.driver' => 'log']);
    $country = Country::query()->create(['name' => 'Tanzania', 'iso2' => 'TZ', 'iso3' => 'TZA', 'currency' => 'TZS', 'phone_code' => '255', 'flag' => 'flags/tz.jpg']);
    $city = City::query()->create(['name' => 'Dar es Salaam', 'country_id' => $country->id]);
    $district = District::query()->create(['name' => 'Central', 'city_id' => $city->id]);
    DB::table('business_types')->insert(['name' => 'Restaurant']);
    $vendor = Vendor::query()->create(['name' => 'Checkout test vendor', 'email' => 'checkout@example.test', 'country_id' => $country->id]);
    $business = Business::query()->create([
        'name' => 'Checkout test restaurant', 'vendor_id' => $vendor->id,
        'district_id' => $district->id, 'business_type_id' => 1, 'location' => 'Dar es Salaam',
        'timezone' => 'Africa/Dar_es_Salaam', 'is_active' => true,
        'order_prefix' => 'TEST', 'code_prefix' => 'TEST', 'current_order_number' => 0,
    ]);

    $paymentMethod = PaymentMethod::query()->create(['name' => 'Cash', 'code' => 'cash', 'requires_identifier' => false, 'is_active' => true]);
    BusinessPaymentMethod::query()->create(['business_id' => $business->id, 'payment_method_id' => $paymentMethod->id, 'status' => 'active', 'is_enabled' => true, 'uuid' => (string) Str::uuid()]);

    $channel = OrderingChannel::query()->create(['slug' => 'dine_in', 'name' => 'Dine in', 'is_active' => true, 'uuid' => (string) Str::uuid()]);
    $business->orderingChannels()->attach($channel->id, ['is_enabled' => true]);
    foreach (['Pending', 'Processing', 'Completed', 'Cancelled'] as $status) {
        DB::table('order_statuses')->insertOrIgnore(['name' => $status]);
    }
    foreach (['Pending', 'Completed', 'Failed'] as $status) {
        DB::table('payment_statuses')->insertOrIgnore(['name' => $status]);
    }

    $section = Section::query()->create(['business_id' => $business->id, 'user_id' => 1, 'name' => 'Menu', 'description' => 'Checkout test menu', 'uuid' => (string) Str::uuid()]);
    $code = Code::query()->create(['code' => 'TST00001', 'codable_id' => $section->id, 'codable_type' => Section::class, 'uuid' => (string) Str::uuid()]);
    $category = Category::query()->create(['business_id' => $business->id, 'name' => 'Drinks', 'uuid' => (string) Str::uuid()]);
    $item = Item::query()->create(['category_id' => $category->id, 'name' => 'Test tea', 'description' => 'Test item', 'price' => 2500, 'currency' => 'TZS', 'discount' => 0, 'final_price' => 2500, 'is_active' => true, 'uuid' => (string) Str::uuid()]);

    $otp = null;
    Log::spy();
    $intent = $this->postJson('/v1/orders/checkout-intents', ['code' => $code->code, 'channel' => 'dine_in'])
        ->assertOk()->json('data.intent');
    $start = $this->postJson('/v1/orders', [
        'code' => $code->code, 'channel' => 'dine_in', 'checkout_intent' => $intent,
        'phone' => '0758483019', 'items' => [['uuid' => $item->uuid, 'quantity' => 1]],
    ])->assertOk();

    $verificationUuid = $start->json('data.verification.uuid');
    $verification = OrderCheckoutVerification::query()->where('uuid', $verificationUuid)->firstOrFail();
    Log::shouldHaveReceived('info')->withArgs(function ($message, $context) use (&$otp) {
        if ($message === 'Order checkout verification code (local testing only)') $otp = $context['otp'] ?? null;
        return true;
    });
    expect($otp)->toMatch('/^\d{4}$/');

    (new SendOrderCheckoutVerificationWhatsApp($verificationUuid, $otp, 1))->handle(app(WhatsAppMessagingService::class));
    expect($verification->fresh()->whatsapp_status)->toBe('sent')
        ->and($verification->fresh()->whatsapp_message_id)->toBe("local-{$verificationUuid}");

    $completed = $this->postJson("/v1/orders/checkout-verifications/{$verificationUuid}/confirm", ['otp' => $otp])
        ->assertOk()->assertJsonPath('data.order.channel', 'dine_in');
    expect($completed->json('data.order.number'))->toStartWith('TEST-')
        ->and($verification->fresh()->order_id)->not->toBeNull()
        ->and($verification->fresh()->phone)->toBeNull()
        ->and(DB::table('orders')->count())->toBe(1);
});
