<?php

namespace App\Http\Controllers\Api\V1\Order;

use App\Exceptions\InvalidPhoneNumberException;
use App\Http\Controllers\Api\V1\Order\Trait\PhoneVerificationTrait;
use App\Http\Controllers\Api\BaseController;
use App\Models\Business\OrderingChannel;
use App\Models\Business\Business;
use App\Models\Customer\Customer;
use App\Http\Requests\Order\ChangePhoneNumberRequest;
use App\Http\Requests\Order\OrderRequest;
use App\Http\Requests\Order\PhoneVerifyRequest;
use App\Http\Requests\Order\SendOrderHistoryVerificationRequest;
use App\Http\Requests\Order\VerifyOrderHistoryVerificationRequest;
use App\Models\Order\Order;
use App\Models\Order\OrderCheckoutVerification;
use App\Models\Order\OrderHistoryVerification;
use App\Models\Order\OrderCustomerSession;
use App\Models\Order\OrderFeedback;
use App\Models\Order\OrderStatus;
use App\Models\Payment\PaymentStatus;
use App\Models\Section\Code;
use App\Jobs\WhatsApp\SendOrderCheckoutVerificationWhatsApp;
use App\Repositories\Customer\CustomerRepository;
use App\Repositories\Order\OrderRepository;
use App\Services\PhoneNumberNormalizer;
use App\Services\MenuAvailabilityService;
use App\Services\Order\GuestOrderSessionService;
use App\Services\Order\GuestCustomerSessionService;
use App\Services\Order\BusinessLocalSchedule;
use App\Services\Business\BusinessActivationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Carbon\Carbon;

class OrderController extends BaseController
{
    private const CHECKOUT_SESSION_MINUTES = 5;
    private const CHECKOUT_CODE_MINUTES = 5;

    protected OrderRepository $orders;
    protected CustomerRepository $customers;

    use PhoneVerificationTrait;

    public function __construct(
        OrderRepository $orders,
        CustomerRepository $customers,
        private readonly GuestOrderSessionService $guestSessions,
        private readonly GuestCustomerSessionService $guestCustomerSessions,
    ) {
        $this->orders = $orders;
        $this->customers = $customers;
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Issue a short-lived, one-time checkout intent before a guest can request
     * a WhatsApp verification code. This gives the server a trusted checkout
     * boundary without relying on browser-only checks or an external bot service.
     */
    public function createCheckoutIntent(Request $request)
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255'],
            'channel' => ['sometimes', 'string', 'max:24'],
        ]);
        $channel = $validated['channel'] ?? 'dine_in';
        $code = Code::query()
            ->with('codable.business')
            ->whereCode($validated['code'])
            ->first();

        if (!$code) {
            return $this->sendError('code not found', [], HTTP_NOT_FOUND);
        }
        if (!in_array($channel, OrderingChannel::activeSlugs(), true)) {
            return $this->sendError('The ordering channel is invalid.', ['channel' => $channel], HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($reason = $this->checkoutUnavailableReason($code, $channel)) {
            return $this->sendError($reason, [], HTTP_UNPROCESSABLE_ENTITY);
        }

        $intent = Str::random(96);
        Cache::put(
            $this->checkoutIntentCacheKey($intent),
            [
                'code_id' => (int) $code->id,
                'channel' => $channel,
                'ip' => $request->ip(),
            ],
            now()->addMinutes(10),
        );

        return $this->sendResponse([
            'intent' => $intent,
            'expires_at' => now()->addMinutes(10),
        ], 'Checkout intent created.', HTTP_OK);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(OrderRequest $request)
    {
        $channel = $request->input('channel', 'dine_in');
        $code = Code::query()
            ->with('codable.business.district.city.country')
            ->whereCode($request->input('code'))
            ->first();
        if (!$code) {
            return $this->sendError('code not found', [], HTTP_NOT_FOUND);
        }
        if (!in_array($channel, OrderingChannel::activeSlugs(), true)) {
            return $this->sendError('The ordering channel is invalid.', ['channel' => $channel], HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($reason = $this->checkoutUnavailableReason($code, $channel)) {
            return $this->sendError($reason, [], HTTP_UNPROCESSABLE_ENTITY);
        }

        $scheduledFor = $this->resolveOnlineSchedule(
            $code,
            $channel,
            $request->input('scheduled_for_local'),
            $request->input('scheduled_for'),
        );
        $scheduledForIso = $scheduledFor?->toIso8601String();

        $persistentSession = $this->guestCustomerSessions->resolveFromRequest($request);
        if ($persistentSession || $request->filled('guest_session')) {
            $session = $persistentSession ?: $this->guestSessions->resolveForBusiness(
                (int) $code->codable->business->id,
                $request->string('guest_session')->toString(),
            );
            $customer = $session
                ? Customer::query()->find($session->customer_id)
                : null;

            if (! $session || ! $customer) {
                return $this->sendError('Your verified order session has expired. Enter your WhatsApp number to verify again.', [], HTTP_UNAUTHORIZED);
            }

            try {
                $order = $this->orders->store(
                    $code,
                    ['items' => $request->input('items'), 'scheduled_for' => $scheduledForIso],
                    $channel,
                    $customer,
                );
            } catch (ValidationException $exception) {
                return $this->sendError('One or more menu items can no longer be ordered.', $exception->errors(), HTTP_UNPROCESSABLE_ENTITY);
            }

            return $this->sendResponse([
                'order' => $order->fresh(),
            ], 'Your verified session was used. The order has been sent to the business.', HTTP_OK)
                ->withCookie($this->guestSessionCookie($this->guestCustomerSessions->issue($customer)));
        }

        if (! $request->filled('phone')) {
            return $this->sendError('Enter the WhatsApp mobile number to continue.', ['phone' => ['The phone field is required.']], HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $businessCountry = $code->codable->business->district?->city?->country?->iso2;
            $phone = (new PhoneNumberNormalizer())->normalize($request->input('phone'), $businessCountry);
        } catch (InvalidPhoneNumberException $exception) {
            return $this->sendError($exception->getMessage(), [], HTTP_UNPROCESSABLE_ENTITY);
        }

        // Honeypot: real customers never see or fill this field.
        if ($request->filled('company_website')) {
            return $this->sendError('Checkout could not be started. Please try again.', [], HTTP_UNPROCESSABLE_ENTITY);
        }

        // Do not create duplicate verification records when a customer double-clicks
        // or retries while the previous code is still active.
        $activeCheckout = OrderCheckoutVerification::query()
            ->where('code_id', $code->id)
            ->where('phone', $phone)
            ->whereNull('order_id')
            ->whereNull('verified_at')
            ->where('created_at', '>=', now()->subMinutes(self::CHECKOUT_SESSION_MINUTES))
            ->latest('id')
            ->first();

        if ($activeCheckout) {
            return $this->sendResponse([
                'verification' => [
                    'uuid' => $activeCheckout->uuid,
                    'expires_at' => $activeCheckout->expires_at,
                    'session_expires_at' => $activeCheckout->created_at->copy()->addMinutes(self::CHECKOUT_SESSION_MINUTES),
                    'resend_available_at' => ($activeCheckout->code_sent_at ?? $activeCheckout->created_at)->copy()->addSeconds(20),
                ],
            ], 'A verification code is already active. Enter the latest code or wait to request another one.', HTTP_OK);
        }

        $rateLimitKeys = $this->checkoutRateLimitKeys($request, $phone, (int) $code->codable->business->id);
        foreach ($rateLimitKeys as $key => $decaySeconds) {
            if (RateLimiter::tooManyAttempts($key, $this->checkoutRateLimitMaxAttempts($key))) {
                $retryAfter = max(1, RateLimiter::availableIn($key));
                return $this->sendError(
                    "Too many checkout attempts. Please try again in {$retryAfter} seconds.",
                    ['retry_after' => $retryAfter],
                    429,
                );
            }
        }

        // The intent is single-use and bound to this QR code, channel and IP.
        $intent = Cache::pull($this->checkoutIntentCacheKey((string) $request->input('checkout_intent')));
        if (!is_array($intent)
            || (int) ($intent['code_id'] ?? 0) !== (int) $code->id
            || ($intent['channel'] ?? null) !== $channel
            || ($intent['ip'] ?? null) !== $request->ip()) {
            return $this->sendError('Your checkout session expired. Please continue again.', [], 419);
        }

        if (! $this->canDeliverCheckoutVerification()) {
            return $this->sendError('Phone verification delivery is not configured. The order was not created.', [], 503);
        }

        $otp = (string) random_int(1000, 9999);

        Log::info('Order checkout verification code (local testing only)', ['otp' => $otp]);
        $checkout = DB::transaction(function () use ($code, $channel, $phone, $request, $otp, $scheduledForIso) {
            $record = OrderCheckoutVerification::query()->create([
                'code_id' => $code->id,
                'channel' => $channel,
                'phone' => $phone,
                'checkout_payload' => [
                    'scheduled_for' => $scheduledForIso,
                    'items' => collect($request->input('items'))->map(fn(array $item) => [
                        'uuid' => $item['uuid'],
                        'quantity' => $item['quantity'],
                        'comment' => $item['comment'] ?? null,
                        'options' => collect($item['options'] ?? [])->map(fn($option) => [
                            'uuid' => is_array($option) ? $option['uuid'] : $option,
                        ])->values()->all(),
                    ])->values()->all(),
                ],
                'verification_code' => Hash::make($otp),
                'code_sent_at' => now(),
                'whatsapp_send_version' => 1,
                'whatsapp_status' => 'queued',
                'expires_at' => now()->addMinutes(self::CHECKOUT_CODE_MINUTES),
            ]);

            DB::afterCommit(fn() => SendOrderCheckoutVerificationWhatsApp::dispatch($record->uuid, $otp, 1)
                ->onQueue(config('whatsapp.queue')));

            return $record;
        });

        foreach ($rateLimitKeys as $key => $decaySeconds) {
            RateLimiter::hit($key, $decaySeconds);
        }

        return $this->sendResponse([
            'verification' => [
                'uuid' => $checkout->uuid,
                'expires_at' => $checkout->expires_at,
                'session_expires_at' => $checkout->created_at->copy()->addMinutes(self::CHECKOUT_SESSION_MINUTES),
            ],
        ], 'Verification code is being sent to your WhatsApp number.', HTTP_OK);
    }

    private function checkoutIntentCacheKey(string $intent): string
    {
        return 'checkout-intent:' . hash('sha256', $intent);
    }

    /** @return array<string, int> */
    private function checkoutRateLimitKeys(Request $request, string $phone, int $businessId): array
    {
        $ipHash = hash('sha256', (string) $request->ip());
        $phoneHash = hash('sha256', $phone . '|' . $businessId);

        return [
            'checkout-start:ip:' . $ipHash => 600,
            'checkout-start:phone:' . $phoneHash => 900,
            // Keep the daily protection tied to the business as well. A customer
            // should not be blocked at every business after testing or ordering
            // at one location, and a shared restaurant Wi-Fi must not block all
            // customers through one daily IP bucket.
            'checkout-start:daily-phone:' . $phoneHash => 86400,
        ];
    }

    private function checkoutRateLimitMaxAttempts(string $key): int
    {
        return str_contains($key, ':daily-')
            ? 20
            : (str_contains($key, ':phone:') ? 3 : 5);
    }

    public function confirmCheckoutVerification(PhoneVerifyRequest $request, string $uuid)
    {
        try {
            $result = DB::transaction(function () use ($request, $uuid) {
                $checkout = OrderCheckoutVerification::query()
                    ->where('uuid', $uuid)
                    ->lockForUpdate()
                    ->first();

                if (!$checkout) {
                    return ['error' => 'Checkout verification was not found. Please start checkout again.', 'status' => HTTP_NOT_FOUND];
                }
                // Make a successful confirmation safe to retry if the browser
                // did not receive the first response.
                if ($checkout->order_id && Hash::check($request->input('otp'), $checkout->verification_code)) {
                    $completedOrder = Order::query()->find($checkout->order_id);
                    return $completedOrder
                        ? ['order' => $completedOrder, 'customer' => Customer::query()->findOrFail($completedOrder->customer_id)]
                        : ['error' => 'The order linked to this verification could not be found.', 'status' => HTTP_NOT_FOUND];
                }
                if ($checkout->created_at->copy()->addMinutes(self::CHECKOUT_SESSION_MINUTES)->isPast()) {
                    return ['error' => 'This checkout session has expired. Start checkout again.', 'status' => 410];
                }
                if ($checkout->expires_at->isPast()) {
                    return ['error' => 'This verification code has expired. Request a new code.', 'status' => 410];
                }
                if ($checkout->attempts >= 5) {
                    return ['error' => 'Too many incorrect codes. Request a new code to continue.', 'status' => 429];
                }
                if (!Hash::check($request->input('otp'), $checkout->verification_code)) {
                    $checkout->increment('attempts');
                    return ['error' => 'The verification code is incorrect.', 'status' => HTTP_BAD_REQUEST];
                }

                $code = Code::query()
                    ->with('codable.business.district.city.country')
                    ->find($checkout->code_id);
                if (!$code) {
                    return ['error' => 'This menu is no longer available. Please scan its QR code again.', 'status' => HTTP_UNPROCESSABLE_ENTITY];
                }

                if ($reason = $this->checkoutUnavailableReason($code, $checkout->channel)) {
                    return ['error' => $reason, 'status' => HTTP_UNPROCESSABLE_ENTITY];
                }

                $payload = $checkout->checkout_payload;
                $scheduledFor = $this->resolveOnlineSchedule($code, $checkout->channel, null, $payload['scheduled_for'] ?? null);
                $payload['scheduled_for'] = $scheduledFor?->toIso8601String();
                $payload['phone'] = $checkout->phone;
                $order = $this->orders->store($code, $payload, $checkout->channel);
                $order->forceFill(['phone_verified_at' => now()])->save();

                $checkout->forceFill([
                    'verified_at' => now(),
                    'order_id' => $order->id,
                    'customer_id' => $order->customer_id,
                    // The canonical phone now lives on customers. Keep the
                    // checkout row free of copied personal data after OTP.
                    'phone' => null,
                ])->save();

                return [
                    'order' => $order->fresh(),
                    'customer' => Customer::query()->findOrFail($order->customer_id),
                ];
            });
        } catch (InvalidPhoneNumberException $exception) {
            return $this->sendError($exception->getMessage(), [], HTTP_UNPROCESSABLE_ENTITY);
        } catch (ValidationException $exception) {
            return $this->sendError('One or more menu items can no longer be ordered.', $exception->errors(), HTTP_UNPROCESSABLE_ENTITY);
        }

        if (isset($result['error'])) {
            return $this->sendError($result['error'], [], $result['status']);
        }

        return $this->sendResponse(
            ['order' => $result['order']],
            'Phone verified. Your order has been sent to the business and is waiting for approval.',
            HTTP_OK
        )->withCookie($this->guestSessionCookie($this->guestCustomerSessions->issue($result['customer'])));
    }

    /**
     * List a verified guest's active orders for only the currently scanned business.
     */
    public function activeGuestOrders(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'business_uuid' => ['required', 'uuid'],
            'access_token' => ['nullable', 'string', 'max:160'],
        ]);
        if ($validator->fails()) {
            return $this->sendError('Valid business and verified session are required.', $validator->errors(), HTTP_UNPROCESSABLE_ENTITY);
        }

        $persistentSession = $this->guestCustomerSessions->resolveFromRequest($request);
        [$sessionUuid, $secret] = array_pad(explode('.', (string) $request->input('access_token'), 2), 2, null);
        $session = $secret
            ? OrderCustomerSession::query()->where('uuid', $sessionUuid)->where('expires_at', '>', now())->first()
            : null;
        if (! $persistentSession && (!$session || !Hash::check($secret, $session->token_hash))) {
            return $this->sendError('Your order session has expired. Verify your phone again to view active orders.', [], HTTP_UNAUTHORIZED);
        }

        $business = Business::query()->where('uuid', $request->input('business_uuid'))->first();
        if (!$business) {
            return $this->sendError('Business not found.', [], HTTP_NOT_FOUND);
        }
        if (! $persistentSession && (int) $session->business_id !== (int) $business->id) {
            return $this->sendError('This verified order session belongs to a different business.', [], HTTP_FORBIDDEN);
        }

        $statuses = OrderStatus::query()->get(['id', 'name']);
        $statusNameById = $statuses->mapWithKeys(fn($status) => [(string) $status->id => $status->name]);
        $activeStatusIds = $statuses
            ->whereIn('name', ['Pending', 'Awaiting payment', 'Scheduled', 'Processing'])
            ->map(fn($status) => (string) $status->id)
            ->values()
            ->all();
        $terminalStatusIds = $statuses
            ->whereIn('name', ['Cancelled', 'Refunded'])
            ->map(fn($status) => (string) $status->id)
            ->values()
            ->all();
        $paymentStatuses = PaymentStatus::query()->get(['id', 'name']);
        $paymentStatusNameById = $paymentStatuses->mapWithKeys(fn($status) => [(string) $status->id => $status->name]);
        $pendingPaymentStatusId = $paymentStatuses->firstWhere('name', 'Pending')?->id;

        $orders = Order::query()
            ->with(['items.item'])
            ->where('business_id', $business->id)
            ->where('customer_id', $persistentSession?->customer_id ?? $session->customer_id)
            ->where(function ($query) use ($activeStatusIds, $terminalStatusIds, $pendingPaymentStatusId) {
                $query->whereIn('order_status_id', $activeStatusIds);
                if ($pendingPaymentStatusId !== null) {
                    $query->orWhere(function ($awaitingPayment) use ($pendingPaymentStatusId, $terminalStatusIds) {
                        $awaitingPayment->where('payment_status_id', $pendingPaymentStatusId);
                        if ($terminalStatusIds) {
                            $awaitingPayment->whereNotIn('order_status_id', $terminalStatusIds);
                        }
                    });
                }
            })
            ->latest('created_at')
            ->limit(10)
            ->get()
            ->map(fn(Order $order) => [
                'uuid' => $order->uuid,
                'number' => $order->number,
                'status' => $statusNameById[(string) $order->order_status_id] ?? 'Pending',
                'payment_status' => $paymentStatusNameById[(string) $order->payment_status_id] ?? 'Pending',
                'total_amount' => $order->total_amount,
                'currency' => $business->currency ?? 'TZS',
                'created_at' => $order->created_at,
                'items' => $order->items->map(fn($item) => [
                    'name' => $item->item?->name ?? 'Menu item',
                    'quantity' => $item->quantity,
                ])->values(),
            ])->values();

        return $this->sendResponse(['orders' => $orders], 'Active orders retrieved successfully.', HTTP_OK);
    }

    private function issueGuestOrderSession(int $customerId, int $businessId): array
    {
        $secret = Str::random(48);
        $session = OrderCustomerSession::query()->create([
            'business_id' => $businessId,
            'customer_id' => $customerId,
            'token_hash' => Hash::make($secret),
            'expires_at' => now()->addDays(7),
        ]);

        return [
            'access_token' => $session->uuid . '.' . $secret,
            'expires_at' => $session->expires_at,
        ];
    }

    public function guestSession(Request $request)
    {
        $session = $this->guestCustomerSessions->resolveFromRequest($request);
        if (! $session) {
            return $this->sendResponse(['guest_session' => null], 'No verified guest session found.', HTTP_OK);
        }

        $customer = Customer::query()->find($session->customer_id);
        if (! $customer) {
            return $this->sendResponse(['guest_session' => null], 'No verified guest session found.', HTTP_OK);
        }

        return $this->sendResponse(['guest_session' => [
            'masked_phone' => $this->maskedPhone($customer->phone_e164 ?? $customer->phone),
            'expires_at' => $session->expires_at,
        ]], 'Verified guest session restored.', HTTP_OK);
    }

    public function forgetGuestSession(Request $request)
    {
        $this->guestCustomerSessions->forgetFromRequest($request);

        return $this->sendResponse([], 'Verified guest session cleared.', HTTP_OK)
            ->withoutCookie(config('guest-session.cookie'), '/', config('guest-session.domain'));
    }

    private function guestSessionCookie(array $issued)
    {
        return cookie(
            config('guest-session.cookie'),
            $issued['access_token'],
            max(1, now()->diffInMinutes($issued['session']->expires_at, false)),
            '/',
            config('guest-session.domain') ?: null,
            (bool) config('guest-session.secure'),
            true,
            false,
            config('guest-session.same_site'),
        );
    }

    private function maskedPhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        return strlen($digits) > 6
            ? '+' . substr($digits, 0, 3) . str_repeat('•', strlen($digits) - 6) . substr($digits, -3)
            : null;
    }

    private function canAccessGuestOrder(Request $request, Order $order, ?string $legacyToken): bool
    {
        $session = $this->guestCustomerSessions->resolveFromRequest($request);
        if ($session && (int) $session->customer_id === (int) $order->customer_id) {
            return true;
        }

        return (bool) $this->guestSessions->resolveForOrder($order, $legacyToken);
    }

    public function resendCheckoutVerification(string $uuid)
    {
        if (! $this->canDeliverCheckoutVerification()) {
            return $this->sendError('Phone verification delivery is not configured.', [], 503);
        }

        $result = DB::transaction(function () use ($uuid) {
            $checkout = OrderCheckoutVerification::query()->where('uuid', $uuid)->lockForUpdate()->first();
            if (! $checkout) {
                return ['error' => 'Checkout verification was not found.', 'status' => HTTP_NOT_FOUND];
            }
            if ($checkout->order_id || $checkout->verified_at) {
                return ['error' => 'This checkout has already been verified.', 'status' => HTTP_UNPROCESSABLE_ENTITY];
            }

            $sessionExpiresAt = $checkout->created_at->copy()->addMinutes(self::CHECKOUT_SESSION_MINUTES);
            if (now()->gte($sessionExpiresAt)) {
                return ['error' => 'This checkout has expired. Please start checkout again.', 'status' => 410];
            }

            $resendAvailableAt = ($checkout->code_sent_at ?? $checkout->created_at)->copy()->addSeconds(20);
            if (now()->lt($resendAvailableAt)) {
                $seconds = max(1, $resendAvailableAt->getTimestamp() - now()->getTimestamp());
                return ['error' => "Please wait {$seconds} seconds before requesting another code.", 'status' => 429];
            }
            if ($checkout->resend_count >= 3) {
                return [
                    'error' => 'We have sent the maximum number of codes for this verification session. Enter the latest code, or choose a different phone number to start again.',
                    'status' => 429,
                ];
            }

            $otp = (string) random_int(1000, 9999);
            $codeExpiresAt = min(now()->addMinutes(self::CHECKOUT_CODE_MINUTES), $sessionExpiresAt);
            $sendVersion = $checkout->whatsapp_send_version + 1;
            $checkout->forceFill([
                'verification_code' => Hash::make($otp),
                'code_sent_at' => now(),
                'attempts' => 0,
                'resend_count' => $checkout->resend_count + 1,
                'expires_at' => $codeExpiresAt,
                'whatsapp_send_version' => $sendVersion,
                'whatsapp_status' => 'queued',
                'whatsapp_message_id' => null,
                'whatsapp_sent_at' => null,
                'whatsapp_last_attempt_at' => null,
                'whatsapp_failure_reason' => null,
            ])->save();

            DB::afterCommit(fn() => SendOrderCheckoutVerificationWhatsApp::dispatch($checkout->uuid, $otp, $sendVersion)
                ->onQueue(config('whatsapp.queue')));

            return ['checkout' => $checkout];
        });

        if (isset($result['error'])) {
            return $this->sendError($result['error'], [], $result['status']);
        }

        return $this->sendResponse([
            'resend_available_at' => now()->addSeconds(20),
        ], 'A new verification code is being sent to your WhatsApp number.', HTTP_OK);
    }

    /** Replace the phone number and code on an uncompleted guest checkout. */
    public function changeCheckoutVerificationPhone(Request $request, string $uuid)
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'min:8', 'max:16'],
        ]);

        if (! $this->canDeliverCheckoutVerification()) {
            return $this->sendError('Phone verification delivery is not configured.', [], 503);
        }

        $checkoutSnapshot = OrderCheckoutVerification::query()->where('uuid', $uuid)->first();
        if (! $checkoutSnapshot) {
            return $this->sendError('Checkout verification was not found.', [], HTTP_NOT_FOUND);
        }

        $code = Code::query()->with('codable.business.district.city.country')->find($checkoutSnapshot->code_id);
        $businessCountry = $code?->codable?->business?->district?->city?->country?->iso2;
        if (! $code || ! $businessCountry) {
            return $this->sendError('The business country could not be determined for this checkout.', [], HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $phone = (new PhoneNumberNormalizer())->normalize($validated['phone'], $businessCountry);
        } catch (InvalidPhoneNumberException $exception) {
            return $this->sendError($exception->getMessage(), [], HTTP_UNPROCESSABLE_ENTITY);
        }

        $result = DB::transaction(function () use ($uuid, $phone) {
            $checkout = OrderCheckoutVerification::query()
                ->where('uuid', $uuid)
                ->lockForUpdate()
                ->first();

            if (! $checkout) {
                return ['error' => 'Checkout verification was not found.', 'status' => HTTP_NOT_FOUND];
            }
            if ($checkout->order_id || $checkout->verified_at) {
                return ['error' => 'This checkout has already been verified.', 'status' => HTTP_UNPROCESSABLE_ENTITY];
            }

            $sessionExpiresAt = $checkout->created_at->copy()->addMinutes(self::CHECKOUT_SESSION_MINUTES);
            if (now()->gte($sessionExpiresAt)) {
                return ['error' => 'This checkout has expired. Please start checkout again.', 'status' => 410];
            }
            if ($checkout->phone === $phone) {
                return ['error' => 'Enter a different phone number to receive a new code.', 'status' => HTTP_UNPROCESSABLE_ENTITY];
            }
            if ($checkout->resend_count >= 3) {
                return ['error' => 'The maximum number of codes has been sent for this checkout. Start checkout again to use another number.', 'status' => 429];
            }

            $otp = (string) random_int(1000, 9999);
            $codeExpiresAt = min(now()->addMinutes(self::CHECKOUT_CODE_MINUTES), $sessionExpiresAt);
            $sendVersion = $checkout->whatsapp_send_version + 1;
            $checkout->forceFill([
                'phone' => $phone,
                'verification_code' => Hash::make($otp),
                'code_sent_at' => now(),
                'attempts' => 0,
                'resend_count' => $checkout->resend_count + 1,
                'expires_at' => $codeExpiresAt,
                'whatsapp_send_version' => $sendVersion,
                'whatsapp_status' => 'queued',
                'whatsapp_message_id' => null,
                'whatsapp_sent_at' => null,
                'whatsapp_last_attempt_at' => null,
                'whatsapp_failure_reason' => null,
            ])->save();

            DB::afterCommit(fn () => SendOrderCheckoutVerificationWhatsApp::dispatch($checkout->uuid, $otp, $sendVersion)
                ->onQueue(config('whatsapp.queue')));

            return ['checkout' => $checkout];
        });

        if (isset($result['error'])) {
            return $this->sendError($result['error'], [], $result['status']);
        }

        return $this->sendResponse([
            'phone' => '+' . $phone,
            'resend_available_at' => now()->addSeconds(20),
        ], 'A new verification code is being sent to your updated WhatsApp number.', HTTP_OK);
    }

    public function resumeCheckoutVerification(string $uuid)
    {
        $checkout = OrderCheckoutVerification::query()->where('uuid', $uuid)->first();
        if (!$checkout) {
            return $this->sendError('Checkout verification was not found. Please start checkout again.', [], HTTP_NOT_FOUND);
        }
        $code = Code::query()->with('codable.business')->find($checkout->code_id);
        $businessUuid = $code?->codable?->business?->uuid;
        if (!$businessUuid) {
            return $this->sendError('The business for this checkout could not be found. Please scan its QR code again.', [], HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($checkout->order_id) {
            $order = Order::query()->find($checkout->order_id);
            if ($order) {
                $issued = $this->guestCustomerSessions->issue(Customer::query()->findOrFail($order->customer_id));
                return $this->sendResponse([
                    'verification' => [
                        'completed' => true,
                        'order_number' => $order->number,
                        'business_uuid' => $businessUuid,
                    ],
                ], 'This checkout was already completed.', HTTP_OK)->withCookie($this->guestSessionCookie($issued));
            }
        }
        if ($checkout->verified_at) {
            return $this->sendError('This checkout has already been verified.', [], 409);
        }
        if ($checkout->created_at->copy()->addMinutes(self::CHECKOUT_SESSION_MINUTES)->isPast()) {
            return $this->sendError('This checkout has expired. Please start checkout again.', [], 410);
        }

        $digits = preg_replace('/\\D+/', '', (string) $checkout->phone);
        $maskedPhone = strlen($digits) > 6
            ? '+' . substr($digits, 0, 3) . str_repeat('•', strlen($digits) - 6) . substr($digits, -3)
            : '+' . str_repeat('•', max(0, strlen($digits) - 2)) . substr($digits, -2);

        return $this->sendResponse([
            'verification' => [
                'business_uuid' => $businessUuid,
                'masked_phone' => $maskedPhone,
                'expires_at' => $checkout->expires_at,
                'session_expires_at' => $checkout->created_at->copy()->addMinutes(self::CHECKOUT_SESSION_MINUTES),
                'code_expired' => $checkout->expires_at->isPast(),
                'resend_available_at' => ($checkout->code_sent_at ?? $checkout->created_at)->copy()->addSeconds(20),
                'delivery_status' => $checkout->whatsapp_status,
            ],
        ], 'Pending phone verification restored.', HTTP_OK);
    }

    private function canDeliverCheckoutVerification(): bool
    {
        if (app()->environment(['local', 'testing'])) {
            return true;
        }

        return (bool) config('whatsapp.enabled') && config('whatsapp.driver') === 'meta';
    }

    private function checkoutUnavailableReason(Code $code, string $channel): ?string
    {
        if (!in_array($channel, OrderingChannel::activeSlugs(), true)) {
            return 'This ordering channel is no longer available.';
        }
        if (!$code->is_active) {
            return 'This menu QR code is disabled. Please contact the business.';
        }

        $business = $code->codable?->business;
        if (!$business || !$business->is_active) {
            return 'This business is currently unavailable.';
        }
        $activation = app(BusinessActivationService::class)->status($business);
        if (! $activation['manual_payment_ready']) {
            return 'This business is not currently ready to accept guest orders.';
        }
        if (!$this->channelEnabled($business, $channel)) {
            return 'This ordering channel is not enabled for this business.';
        }
        if ($code->codable instanceof \App\Models\Section\ServicePoint && !$code->codable->is_active) {
            return 'This table, room, or service point is not currently accepting orders.';
        }
        if ($code->codable instanceof \App\Models\Section\ServicePoint
            && !$code->codable->orderingChannels()->where('slug', $channel)->exists()) {
            return 'This service point is not enabled for the selected ordering channel.';
        }

        $businessStatus = app(MenuAvailabilityService::class)->businessStatus($business);
        if ($channel !== 'online' && !$businessStatus['is_open_now']) {
            return $businessStatus['reason'];
        }

        return null;
    }

    private function resolveOnlineSchedule(Code $code, string $channel, mixed $scheduledForLocal, mixed $legacyScheduledFor): ?Carbon
    {
        if ($channel !== 'online') {
            return null;
        }

        $scheduleInput = is_string($scheduledForLocal) ? trim($scheduledForLocal) : '';
        $legacyInput = is_string($legacyScheduledFor) ? trim($legacyScheduledFor) : '';
        abort_unless($scheduleInput !== '' || $legacyInput !== '', HTTP_UNPROCESSABLE_ENTITY,
            'Choose a future date and time for this online order.');

        $business = $code->codable?->business;
        $business?->loadMissing('timezoneDefinition');
        $timezone = $business?->timezoneDefinition?->identifier ?: ($business?->timezone ?: 'UTC');
        try {
            // New clients send datetime-local as a wall-clock value. Interpret it
            // in the business timezone rather than the guest device timezone.
            $selected = $scheduleInput !== ''
                ? app(BusinessLocalSchedule::class)->toCarbon($scheduleInput, $timezone)
                : Carbon::parse($legacyInput)->setTimezone($timezone);
        } catch (\Throwable) {
            abort(HTTP_UNPROCESSABLE_ENTITY, 'Choose a valid future date and time.');
        }

        abort_unless($selected->isFuture(), HTTP_UNPROCESSABLE_ENTITY,
            'The online order time must be in the future.');
        abort_unless($selected->lessThanOrEqualTo(now($timezone)->addDays(30)), HTTP_UNPROCESSABLE_ENTITY,
            'Online orders can only be scheduled up to 30 days ahead.');

        $hours = $business?->openingHours()->where('day_of_week', $selected->dayOfWeek)->where('is_closed', false)->get() ?? collect();
        if ($hours->isNotEmpty()) {
            $time = $selected->format('H:i:s');
            $open = $hours->contains(function ($hour) use ($time): bool {
                if (!$hour->opens_at || !$hour->closes_at) return false;
                return $hour->opens_at <= $hour->closes_at
                    ? $time >= $hour->opens_at && $time <= $hour->closes_at
                    : $time >= $hour->opens_at || $time <= $hour->closes_at;
            });
            abort_unless($open, HTTP_UNPROCESSABLE_ENTITY,
                'Choose a time within the business opening hours.');
        }

        return $selected->utc();
    }

    private function channelEnabled($business, string $channel): bool
    {
        $setting = $business->orderingChannels()->where('slug', $channel)->where('ordering_channels.is_active', true)->first();
        return $setting ? (bool) $setting->pivot->is_enabled : false;
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $number)
    {
        $order = Order::query()->whereNumber($number)->first();
        if (!$order) {
            return $this->sendError('Order not found', [], HTTP_NOT_FOUND);
        }
        // An order URL can be opened from an approved-order message on a new
        // device. Let that visitor see the order status, but grant actions only
        // when their verified guest session (or payment-link token) matches.
        $canManageOrder = $this->canAccessGuestOrder($request, $order, $request->query('access_token'));
        $relationship = [
            'business',
            'business.district',
            'business.district.city',
            'business.district.city.country',
            'status',
            'paymentStatus',
            'tax',
            'items.options',
            'items.item',
            'code',
            'servicePoint.section',
            'servicePoint.subSection',
            'orderingChannel',
        ];
        if ($canManageOrder) {
            $relationship = array_merge($relationship, [
                'customer',
                'business.contacts',
                'paymentMethod',
                'customerVerification',
                'payment',
                'feedback',
            ]);
        }
        $data['order'] = $order->load($relationship);
        if ($canManageOrder && $data['order']->customer) {
            // The public customer order view never needs the customer's full
            // phone number. Keep the canonical value out of the response while
            // preserving the masked phone shape expected by the client.
            $data['order']->customer->setAttribute(
                'phone_e164',
                $this->maskedPhone($data['order']->customer->phone_e164 ?? $data['order']->customer->phone),
            );
        }
        $data['can_manage_order'] = $canManageOrder;
        return $this->sendResponse($data, 'Order Retrieved successfully', HTTP_OK);
    }

    public function receipt(string $number)
    {
        $order = DB::transaction(function () use ($number) {
            $record = Order::query()->whereNumber($number)->lockForUpdate()->firstOrFail();

            if (! $record->receipt_token) {
                $record->forceFill(['receipt_token' => Str::random(80)])->save();
            }

            return $record;
        });

        abort_unless($order->paymentStatus?->name === 'Completed', HTTP_UNPROCESSABLE_ENTITY, 'A receipt is available after payment is completed.');

        $verificationUrl = rtrim((string) config('paperstick.client_url'), '/') . '/verify/receipt?' . http_build_query([
            'order' => $order->number,
            'token' => $order->receipt_token,
        ]);
        $svg = QrCode::format('svg')->errorCorrection('H')->size(360)->margin(1)->generate($verificationUrl);

        return $this->sendResponse([
            'verification_url' => $verificationUrl,
            'qr_data_uri' => 'data:image/svg+xml;base64,' . base64_encode($svg),
        ], 'Receipt verification details generated successfully.', HTTP_OK);
    }

    public function verifyReceipt(string $number, string $token)
    {
        $order = Order::query()
            ->whereNumber($number)
            ->where('receipt_token', $token)
            ->with([
                'business:id,name,logo_disk,logo_path',
                'business.paymentSetting:business_id,currency',
                'status:id,name',
                'paymentStatus:id,name',
                'tax:id,percent',
                'items:id,order_id,item_id,quantity,total_amount',
                'items.item:id,uuid,name',
                'orderingChannel',
            ])
            ->firstOrFail();

        $status = $order->paymentStatus?->name ?? 'Pending';
        $receiptStatus = match ($status) {
            'Completed' => 'Paid',
            'Refunded' => 'Refunded',
            default => $status,
        };

        return $this->sendResponse([
            'verified' => true,
            'receipt' => [
                'number' => $order->number,
                'status' => $receiptStatus,
                'business_name' => $order->business?->name,
                'business_logo_url' => $order->business?->logo_url,
                'created_at' => $order->created_at,
                'currency' => $order->business?->paymentSetting?->currency ?? 'TZS',
                'subtotal' => $order->total_items_amount,
                'tax_amount' => $order->tax_amount,
                'tax_percent' => $order->tax?->percent,
                'total_amount' => $order->total_amount,
                'items' => $order->items->map(fn ($item) => [
                    'name' => $item->item?->name ?? 'Menu item',
                    'quantity' => $item->quantity,
                    'total_amount' => $item->total_amount,
                ])->values(),
                'channel' => $order->orderingChannel?->name ?? $order->channel,
            ],
        ], 'Receipt verified successfully.', HTTP_OK);
    }

    public function paymentMethods(Request $request, string $number, BusinessActivationService $activation)
    {
        $order = Order::query()
            ->with(['business.paymentSetting'])
            ->whereNumber($number)
            ->first();
        if (! $order) {
            return $this->sendError('Order not found', [], HTTP_NOT_FOUND);
        }
        if (! $this->canAccessGuestOrder($request, $order, $request->query('access_token'))) {
            return $this->sendError('Verify your phone to access payment options for this order.', [], HTTP_UNAUTHORIZED);
        }

        $activationStatus = $activation->status($order->business);
        $methods = $order->business->paymentMethods()
            ->with(['paymentMethod', 'accounts'])
            ->where('is_enabled', true)
            ->where(function ($query): void {
                $query->where('status', 'active')
                    ->orWhereHas(
                        'accounts',
                        fn($accounts) => $accounts
                            ->where('is_enabled', true)
                            ->where('status', 'active')
                    );
            })
            ->orderBy('sort_order')
            ->when(! $activationStatus['manual_payment_ready'], fn($query) => $query->whereRaw('1 = 0'))
            ->get()
            ->map(fn($configuration) => [
                'code' => $configuration->paymentMethod?->code,
                'name' => $configuration->paymentMethod?->name,
                'identifier_label' => $configuration->paymentMethod?->identifier_label,
                'identifier' => $configuration->identifier,
                'bank_name' => $configuration->bank_name,
                'account_holder_name' => $configuration->account_holder_name,
                'instructions' => $configuration->paymentMethod?->instructions,
                'logo_path' => $configuration->paymentMethod?->logo_path,
                'accounts' => $configuration->accounts->filter(fn($account) => $account->is_enabled && $account->status === 'active')->map(fn($account) => [
                    'label' => $account->label,
                    'bank_name' => $account->bank_name,
                    'account_number' => $account->account_number,
                    'account_holder_name' => $account->account_holder_name,
                    'branch_name' => $account->branch_name,
                    'currency' => $account->currency,
                    'status' => $account->status,
                    'is_default' => (bool) $account->is_default,
                ])->values(),
            ])->values();

        return $this->sendResponse([
            'order_number' => $order->number,
            'amount' => $order->due_amount ?: $order->total_amount,
            'currency' => $order->business->paymentSetting?->currency ?? 'TZS',
            'payment_timing' => $order->business->paymentSetting?->payment_timing ?? 'after_approval',
            'ready_for_manual_payments' => $activationStatus['manual_payment_ready'] && $methods->isNotEmpty(),
            'methods' => $methods,
        ], 'Order payment methods retrieved successfully.', HTTP_OK);
    }

    public function verifyPhone(PhoneVerifyRequest $request, Order $order)
    {
        // check if order is available and phone is verified
        $this->verifyPhoneAndOrder($order);

        $customer_verification = $order->customerVerification()->first();

        if (!Hash::check($request->input('otp'), $customer_verification->verification_code)) {
            return $this->sendError('otp did not match', [], HTTP_BAD_REQUEST);
        }

        $data['order'] = $this->orders->verifyPhone($order);

        return $this->sendResponse($data, 'Phone verified successfully', HTTP_OK);
    }

    public function resendPhoneVerificationCode(Order $order)
    {
        // check if order is available and phone is verified
        $this->verifyPhoneAndOrder($order);
        $data['order'] = $this->orders->resendPhoneVerificationCode($order);
        return $this->sendResponse($data, 'Verification code send successfully, Please Check your WhatsApp Inbox.', HTTP_OK);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function changePhone(ChangePhoneNumberRequest $request, Order $order)
    {
        // check if order is available
        if (!$order) {
            return $this->sendError('Order not found', [], HTTP_NOT_FOUND);
        }

        try {
            $data['order'] = $this->orders->changePhone($order, $request->only('phone'));
        } catch (InvalidPhoneNumberException $exception) {
            return $this->sendError($exception->getMessage(), [], HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->sendResponse($data, 'Phone number changed successfully', HTTP_OK);
    }

    /**
     * Update the specified resource in storage.
     */
    /**
     * Send a short-lived code before a guest can access their order history.
     */
    public function sendOrderHistoryVerification(SendOrderHistoryVerificationRequest $request)
    {
        try {
            $phone = (new PhoneNumberNormalizer())->normalize(
                $request->input('phone'),
                $request->input('country')
            );
        } catch (InvalidPhoneNumberException $exception) {
            return $this->sendError($exception->getMessage(), [], HTTP_UNPROCESSABLE_ENTITY);
        }

        $otp = (string) random_int(1000, 9999);

        OrderHistoryVerification::query()->updateOrCreate(
            ['phone' => $phone],
            [
                'verification_code' => Hash::make($otp),
                'verified_at' => null,
                'access_token' => null,
                'expires_at' => now()->addMinutes(10),
            ]
        );

        $message = 'Verification code delivery is not configured.';
        if (app()->environment(['local', 'testing'])) {
            Log::info('Order history verification code (local testing only)', ['otp' => $otp]);
            $message = 'Verification code generated. Check the Laravel log during local testing.';
        }

        return $this->sendResponse([], $message, HTTP_OK);
    }

    /**
     * Confirm the OTP and issue a short-lived token for retrieving a guest's orders.
     */
    public function verifyOrderHistoryVerification(VerifyOrderHistoryVerificationRequest $request)
    {
        try {
            $phone = (new PhoneNumberNormalizer())->normalize(
                $request->input('phone'),
                $request->input('country')
            );
        } catch (InvalidPhoneNumberException $exception) {
            return $this->sendError($exception->getMessage(), [], HTTP_UNPROCESSABLE_ENTITY);
        }

        $verification = OrderHistoryVerification::query()->where('phone', $phone)->first();

        if (! $verification || $verification->expires_at->isPast()) {
            return $this->sendError('This verification code has expired. Request a new code and try again.', [], HTTP_BAD_REQUEST);
        }

        if (! Hash::check($request->input('otp'), $verification->verification_code)) {
            return $this->sendError('The verification code is incorrect.', [], HTTP_BAD_REQUEST);
        }

        $token = Str::random(64);
        $verification->update([
            'verified_at' => now(),
            'access_token' => Hash::make($token),
            'expires_at' => now()->addMinutes(15),
        ]);

        return $this->sendResponse(['token' => $token], 'Phone number verified successfully.', HTTP_OK);
    }

    /**
     * Return order history only after the matching phone number has been verified.
     */
    public function getOrdersByPhone(Request $request, string $phone)
    {
        $country = $request->query('country') ?? $request->query('countryCode');
        $token = $request->query('token');

        if (is_array($country) || is_array($token)) {
            return $this->sendError('The country code is invalid.', [], HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $canonicalPhone = (new PhoneNumberNormalizer())->normalize($phone, $country);
        } catch (InvalidPhoneNumberException $exception) {
            return $this->sendError($exception->getMessage(), [], HTTP_UNPROCESSABLE_ENTITY);
        }

        $verification = OrderHistoryVerification::query()->where('phone', $canonicalPhone)->first();
        if (! $token || ! $verification || ! $verification->verified_at || $verification->expires_at->isPast() || ! Hash::check($token, $verification->access_token ?? '')) {
            return $this->sendError('Verify this phone number before viewing its order history.', [], HTTP_UNAUTHORIZED);
        }

        $customer = $this->customers->findCustomerByPhone($canonicalPhone);

        if (!$customer || !$customer->orders()->exists()) {
            return $this->sendError('No orders found for this phone number', [], HTTP_NOT_FOUND);
        }

        $orders = $customer->orders()
            ->with([
                'customer',
                'business',
                'business.district',
                'business.district.city',
                'business.district.city.country',
                'status',
                'paymentMethod',
                'paymentStatus',
                'items',
                'items.item',
            ])
            ->latest()
            ->get();

        // The matching phone is the lookup credential, not response data.
        $orders->each(fn(Order $order) => $order->customer?->makeHidden(['phone']));

        return $this->sendResponse($orders, 'Orders retrieved successfully', HTTP_OK);
    }

    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function rating(Request $request, Order $order)
    {
        $validated = $request->validate([
            'rate' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'access_token' => ['nullable', 'string', 'max:160'],
        ]);
        if (! $this->canAccessGuestOrder($request, $order, $validated['access_token'] ?? null)) {
            return $this->sendError('Verify your phone to rate this order.', [], HTTP_UNAUTHORIZED);
        }
        if ($order->status()->where('name', 'Served')->doesntExist()) {
            return $this->sendError('You can rate this order after it has been served.', [], HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($order->rate !== null) {
            return $this->sendError('This order has already been rated.', [], 409);
        }

        $this->orders->rating($order, [
            'rate' => $validated['rate'],
            'comment' => $validated['comment'] ?? null,
        ]);
        $data['order'] = $order->fresh();
        return $this->sendResponse($data, 'Thanks for your review, It will help us improve', HTTP_OK);
    }

    public function feedback(Request $request, Order $order)
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'in:service,platform'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'access_token' => ['nullable', 'string', 'max:160'],
        ]);

        if (! $this->canAccessGuestOrder($request, $order, $validated['access_token'] ?? null)) {
            return $this->sendError('Verify your phone to share feedback for this order.', [], HTTP_UNAUTHORIZED);
        }

        $result = DB::transaction(function () use ($order, $validated) {
            $lockedOrder = Order::query()
                ->with(['status', 'paymentStatus'])
                ->lockForUpdate()
                ->findOrFail($order->id);

            $isServiceFeedback = $validated['type'] === 'service';
            if ($isServiceFeedback && $lockedOrder->status?->name !== 'Served') {
                return ['error' => 'You can rate the business service after your order has been served.', 'status' => HTTP_UNPROCESSABLE_ENTITY];
            }

            if (! $isServiceFeedback && $lockedOrder->paymentStatus?->name !== 'Completed') {
                return ['error' => 'You can rate the Paperstic payment experience after payment is completed.', 'status' => HTTP_UNPROCESSABLE_ENTITY];
            }

            if (OrderFeedback::query()
                ->where('order_id', $lockedOrder->id)
                ->where('type', $validated['type'])
                ->exists()
            ) {
                return ['error' => 'Feedback for this part of your order has already been submitted.', 'status' => Response::HTTP_CONFLICT];
            }

            if ($isServiceFeedback && $lockedOrder->rate !== null) {
                return ['error' => 'Feedback for this business service has already been submitted.', 'status' => Response::HTTP_CONFLICT];
            }

            $feedback = OrderFeedback::query()->create([
                'order_id' => $lockedOrder->id,
                'business_id' => $lockedOrder->business_id,
                'customer_id' => $lockedOrder->customer_id,
                'type' => $validated['type'],
                'rating' => $validated['rating'],
                'comment' => $validated['comment'] ?? null,
                'submitted_at' => now(),
            ]);

            // Preserve the existing business-service rating fields while reports move to order_feedback.
            if ($isServiceFeedback) {
                $lockedOrder->forceFill([
                    'rate' => $validated['rating'],
                    'comment' => $validated['comment'] ?? null,
                ])->save();
            }

            return ['feedback' => $feedback];
        });

        if (isset($result['error'])) {
            return $this->sendError($result['error'], [], $result['status']);
        }

        $data = [
            'feedback' => $result['feedback'],
            'order' => $order->fresh(['feedback']),
        ];

        $message = $validated['type'] === 'service'
            ? 'Thanks for reviewing this business. Your feedback helps the team improve.'
            : 'Thanks for reviewing Paperstic. Your feedback helps us improve the ordering experience.';

        return $this->sendResponse($data, $message, HTTP_OK);
    }
}
