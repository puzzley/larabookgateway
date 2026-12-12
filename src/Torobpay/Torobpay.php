<?php

namespace Larabookir\Gateway\Torobpay;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Request;
use Larabookir\Gateway\Enum;
use Larabookir\Gateway\PortAbstract;
use Larabookir\Gateway\PortInterface;

class Torobpay extends PortAbstract implements PortInterface
{
    private const DEFAULT_BASE_URL = 'https://cpg.torobpay.com/';
    private const OAUTH_URL = 'api/online/v1/oauth/token';
    private const ELIGIBLE_URL = 'api/online/offer/v1/eligible';
    private const TOKEN_URL = 'api/online/payment/v1/token';
    private const VERIFY_URL = 'api/online/payment/v1/verify';
    private const SETTLE_URL = 'api/online/payment/v1/settle';
    private const CANCEL_URL = 'api/online/payment/v1/cancel';
    private const STATUS_URL = 'api/online/payment/v1/status';
    private const UPDATE_URL = 'api/online/payment/v1/update';

    protected $cartItems = [];

    protected $discountAmount = 0;

    protected $taxAmount = 0;

    protected $shippingAmount = 0;

    protected $province;

    protected $city;

    protected $address;

    protected $postalCode;

    public function set($amount)
    {
        $this->amount = (int) $amount;

        return $this;
    }

    public function ready()
    {
        $this->sendPayRequest();

        return $this;
    }

    public function redirect()
    {
        $gatewayUrl = $this->getGatewayUrl();

        return \View::make('app.gateway.pay-link-redirector', compact('gatewayUrl'));
    }

    public function verify($transaction)
    {
        parent::verify($transaction);
        $this->userVerify();
        $this->verifyPayment();

        return $this;
    }

    public function setCallback($url)
    {
        $this->callbackUrl = $url;

        return $this;
    }

    public function getCallback()
    {
        if (!$this->callbackUrl) {
            $this->callbackUrl = $this->config->get('gateway.torobpay.callback-url');
        }

        return $this->makeCallback($this->callbackUrl, ['transaction_id' => $this->transactionId()]);
    }

    /**
     * Cart items sent to TorobPay as cartList.cartItems.
     * Each item: name, count, amount (Rial), id, category, product_id, page_url (optional).
     */
    public function setCartItems(array $items)
    {
        $this->cartItems = $items;

        return $this;
    }

    public function setDiscountAmount($amount)
    {
        $this->discountAmount = (int) $amount;

        return $this;
    }

    public function setTaxAmount($amount)
    {
        $this->taxAmount = (int) $amount;

        return $this;
    }

    public function setShippingAmount($amount)
    {
        $this->shippingAmount = (int) $amount;

        return $this;
    }

    public function setProvince($province)
    {
        $this->province = $province;

        return $this;
    }

    public function setCity($city)
    {
        $this->city = $city;

        return $this;
    }

    public function setAddress($address)
    {
        $this->address = $address;

        return $this;
    }

    public function setPostalCode($postalCode)
    {
        $this->postalCode = $postalCode;

        return $this;
    }

    public function isEligible($amount = null)
    {
        $amount = $this->requestAmount($amount !== null ? (int) $amount : (int) $this->amount);
        $body = $this->apiRequest(self::ELIGIBLE_URL, 'GET', 'Bearer', ['amount' => $amount]);

        return $body['response'] ?? $body;
    }

    public function paymentStatus($paymentToken = null)
    {
        $token = $paymentToken ?: $this->refId;
        $body = $this->apiRequest(self::STATUS_URL, 'GET', 'Bearer', ['paymentToken' => $token]);

        return $body['response'] ?? $body;
    }

    public function cancelPayment($paymentToken = null)
    {
        $token = $paymentToken ?: $this->refId;
        $body = $this->apiRequest(self::CANCEL_URL, 'POST', 'Bearer', ['paymentToken' => $token]);

        return $body['response'] ?? $body;
    }

    public function updatePayment(array $payload)
    {
        $body = $this->apiRequest(self::UPDATE_URL, 'POST', 'Bearer', $payload);

        return $body['response'] ?? $body;
    }

    protected function sendPayRequest()
    {
        $this->newTransaction();

        try {
            $data = $this->requestToken();
        } catch (TorobpayException $e) {
            $this->transactionFailed();
            $this->newLog($e->getCode(), mb_substr($e->getMessage(), 0, 255));
            throw $e;
        }

        $this->refId = $data['paymentToken'];
        $this->gatewayUrl = $data['paymentPageUrl'];
        $this->transactionSetRefId();
    }

    protected function userVerify()
    {
        $state = strtoupper((string) Request::input('state', ''));

        if ($state === 'OK') {
            return true;
        }

        $message = $state === 'FAILED'
            ? 'پرداخت در درگاه ترب‌پی ناموفق بود.'
            : 'بازگشت از درگاه ترب‌پی نامعتبر است.';
        $this->transactionFailed();
        $this->newLog(substr($state !== '' ? $state : 'NO_STATE', 0, 10), $message);

        throw new TorobpayException($message, 0);
    }

    protected function verifyPayment()
    {
        $paymentToken = (string) $this->refId;

        if ($paymentToken === '') {
            $this->transactionFailed();
            throw new TorobpayException('توکن پرداخت ترب‌پی ذخیره نشده است.', -1);
        }

        try {
            $this->assertSuccessful(
                $this->apiRequest(self::VERIFY_URL, 'POST', 'Bearer', ['paymentToken' => $paymentToken])
            );
        } catch (TorobpayException $e) {
            $this->transactionFailed();
            $this->newLog($e->getCode(), mb_substr($e->getMessage(), 0, 255));
            throw $e;
        }

        try {
            $settle = $this->assertSuccessful(
                $this->apiRequest(self::SETTLE_URL, 'POST', 'Bearer', ['paymentToken' => $paymentToken])
            );
        } catch (TorobpayException $e) {
            $this->newLog($e->getCode(), mb_substr($e->getMessage(), 0, 255));
            throw $e;
        }

        $this->trackingCode = $settle['response']['transactionId'] ?? $paymentToken;
        $this->transactionSucceed();
        $this->newLog(100, Enum::TRANSACTION_SUCCEED_TEXT);
    }

    private function requestToken()
    {
        $amount = $this->requestAmount($this->amount);
        $payload = [
            'amount' => $amount,
            'paymentMethodTypeDto' => 'INSTALLMENT',
            'returnURL' => $this->getCallback(),
            'transactionId' => (string) $this->transactionId(),
            'cartList' => [$this->buildCartList($amount)],
            'discountAmount' => $this->requestAmount($this->discountAmount),
        ];

        $mobile = $this->normalizedMobile();
        if ($mobile) {
            $payload['mobile'] = $mobile;
            $payload['registration_phone_number'] = $mobile;
        }

        if (!empty($this->name)) {
            $payload['customer_full_name'] = $this->name;
        }
        if (!empty($this->province)) {
            $payload['province'] = $this->province;
        }
        if (!empty($this->city)) {
            $payload['city'] = $this->city;
        }
        if (!empty($this->address)) {
            $payload['address'] = $this->address;
        }
        if (!empty($this->postalCode)) {
            $payload['postalCode'] = $this->postalCode;
        }

        $body = $this->apiRequest(self::TOKEN_URL, 'POST', 'Bearer', $payload);
        $this->assertSuccessful($body);

        $data = $body['response'] ?? [];
        if (empty($data['paymentToken']) || empty($data['paymentPageUrl'])) {
            throw new TorobpayException('پاسخ ترب‌پی برای ساخت پرداخت ناقص است.', 0);
        }

        if (isset($data['amount']) && (int) $data['amount'] !== (int) $amount) {
            throw new TorobpayException('مبلغ پرداخت با پاسخ ترب‌پی همخوانی ندارد.', 0);
        }

        $this->assertPaymentPageUrl($data['paymentPageUrl']);

        return $data;
    }

    private function buildCartList($amount)
    {
        $items = $this->cartItems;
        if (empty($items)) {
            $items = [[
                'name' => $this->description ?: 'سفارش',
                'count' => 1,
                'amount' => $amount,
                'id' => (string) $this->transactionId(),
                'category' => (string) $this->config->get('gateway.torobpay.default-category', 'GENERAL'),
                'product_id' => (string) $this->transactionId(),
                'page_url' => '',
            ]];
        } else {
            foreach ($items as &$item) {
                if (isset($item['amount'])) {
                    $item['amount'] = $this->requestAmount($item['amount']);
                }
            }
            unset($item);
        }

        return [
            'cartId' => (string) $this->transactionId(),
            'totalAmount' => $amount,
            'cartItems' => $items,
            'taxAmount' => $this->requestAmount($this->taxAmount),
            'shippingAmount' => $this->requestAmount($this->shippingAmount),
            'isShipmentIncluded' => $this->shippingAmount > 0,
            'isTaxIncluded' => $this->taxAmount > 0,
        ];
    }

    private function apiRequest($endpoint, $method = 'POST', $tokenType = 'Bearer', array $args = [], $retried = false)
    {
        $url = $this->baseUrl() . ltrim($endpoint, '/');
        $headers = $this->requestHeaders($tokenType);

        $pending = Http::withHeaders($headers)->timeout(30)->acceptJson();

        if (strtoupper($method) === 'GET') {
            $response = $pending->get($url, $args);
        } elseif ($tokenType === 'Basic') {
            $response = $pending->asForm()->post($url, $args);
        } else {
            $response = $pending->asJson()->post($url, $args);
        }

        if ($response->status() === 401 && $tokenType === 'Bearer' && !$retried) {
            Cache::forget($this->tokenCacheKey());
            return $this->apiRequest($endpoint, $method, $tokenType, $args, true);
        }

        $body = $response->json();
        if (!is_array($body)) {
            throw new TorobpayException('پاسخ ترب‌پی نامعتبر است.', $response->status());
        }

        return $body;
    }

    private function requestHeaders($tokenType)
    {
        $clientId = $this->setting('client-id');
        $headers = [
            'user-agent' => 'TorobPay, ' . $clientId,
        ];

        $shopUrl = (string) $this->config->get('gateway.torobpay.shop-url', '');
        if ($shopUrl !== '') {
            $headers['X-TorobPay-Shop-URL'] = $shopUrl;
        }

        if ($tokenType === 'Basic') {
            $headers['Authorization'] = 'Basic ' . base64_encode($clientId . ':' . $this->setting('client-secret'));
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
        } else {
            $headers['Authorization'] = 'Bearer ' . $this->bearerToken();
            $headers['Content-Type'] = 'application/json';
        }

        return $headers;
    }

    private function bearerToken()
    {
        $cached = Cache::get($this->tokenCacheKey());
        if (!empty($cached)) {
            return $cached;
        }

        $body = $this->apiRequest(self::OAUTH_URL, 'POST', 'Basic', [
            'grant_type' => 'password',
            'scope' => 'online-merchant',
            'username' => $this->setting('username'),
            'password' => $this->setting('password'),
        ]);

        $token = $body['access_token'] ?? null;
        if (!$token) {
            $message = $body['errorData']['message']
                ?? ($body['error_description'] ?? ($body['error'] ?? 'احراز هویت ترب‌پی ناموفق بود.'));
            throw new TorobpayException($message, 401);
        }

        $ttl = (int) ($body['expires_in'] ?? 3300);
        Cache::put($this->tokenCacheKey(), $token, max($ttl - 30, 60));

        return $token;
    }

    private function assertSuccessful(array $body)
    {
        if (!empty($body['successful'])) {
            return $body;
        }

        $message = $body['errorData']['message'] ?? ($body['error_description'] ?? 'عملیات ترب‌پی ناموفق بود.');
        throw new TorobpayException($message, 0);
    }

    private function assertPaymentPageUrl($url)
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $apiHost = strtolower((string) parse_url($this->baseUrl(), PHP_URL_HOST));

        $allowed = $host !== '' && (
            $host === 'torobpay.com'
            || substr($host, -12) === '.torobpay.com'
            || ($apiHost !== '' && $host === $apiHost)
        );

        if (!$allowed) {
            throw new TorobpayException('آدرس بازگشت از درگاه ترب‌پی نامعتبر است.', 0);
        }
    }

    private function requestAmount($amount)
    {
        $currency = strtoupper((string) $this->config->get('gateway.torobpay.currency', 'R'));

        if (in_array($currency, ['T', 'IRT', 'TOMAN'], true)) {
            return (int) $amount * 10;
        }

        return (int) $amount;
    }

    private function normalizedMobile()
    {
        $mobile = (string) $this->mobileNumber;
        if ($mobile === '') {
            return null;
        }

        $digits = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];
        $mobile = strtr($mobile, $digits);
        $mobile = preg_replace('/\s+/', '', $mobile);

        if (preg_match('/^09\d{9}$/', $mobile)) {
            return '+98' . substr($mobile, 1);
        }
        if (preg_match('/^9\d{9}$/', $mobile)) {
            return '+98' . $mobile;
        }
        if (preg_match('/^98\d{10}$/', $mobile)) {
            return '+' . $mobile;
        }
        if (preg_match('/^\+98\d{10}$/', $mobile)) {
            return $mobile;
        }

        return null;
    }

    private function baseUrl()
    {
        $base = (string) $this->config->get('gateway.torobpay.base-url', self::DEFAULT_BASE_URL);
        if ($base === '') {
            $base = self::DEFAULT_BASE_URL;
        }

        return rtrim($base, '/') . '/';
    }

    private function setting($key)
    {
        $value = trim((string) $this->config->get('gateway.torobpay.' . $key, ''));
        if ($value === '') {
            throw new TorobpayException('تنظیمات ترب‌پی ناقص است: ' . $key, -1);
        }

        return str_replace('amp;', '', $value);
    }

    private function tokenCacheKey()
    {
        return 'torobpay_bearer_token_' . md5($this->setting('client-id') . $this->setting('username'));
    }
}
