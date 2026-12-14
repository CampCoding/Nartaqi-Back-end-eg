<?php

namespace Modules\Courses\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Talks to Fawaterk.
 *
 * API v3 (OAuth client credentials) is used when FAWATERK_CLIENT_ID / FAWATERK_CLIENT_SECRET are set,
 * otherwise the old v2 API with the vendor API key (Fawaterk stops v2 on 1 Jan 2027).
 * Payments made through v2 keep being checked through v2, whatever the current setting.
 * The vendor API key also signs every webhook (HMAC-SHA256).
 */
class FawaterkClient
{
    private const TOKEN_CACHE_PREFIX = 'fawaterk:oauth:';

    public function baseUrl(): string
    {
        return rtrim((string) config('services.fawaterk.base_url', 'https://app.fawaterk.com'), '/');
    }

    public function apiKey(): ?string
    {
        $key = trim((string) config('services.fawaterk.api_key'));
        return $key !== '' ? $key : null;
    }

    /** New payments go through v3 once the OAuth credentials are set. */
    public function usesV3(): bool
    {
        return filled(config('services.fawaterk.client_id')) && filled(config('services.fawaterk.client_secret'));
    }

    public function version(): string
    {
        return $this->usesV3() ? 'v3' : 'v2';
    }

    /** v2 invoice ids are numbers; v3 intent keys are not (live ones look like "nkfhnbuuhp2kjsy6u1", the docs show UUIDs). */
    public static function versionOfId(string $id): string
    {
        return ctype_digit(trim($id)) ? 'v2' : 'v3';
    }

    // ------------------------------------------------------------------ payments

    /**
     * Creates the checkout link. Returns ['version', 'id' (intent_key or invoice_id), 'url', 'raw'].
     *
     * @param array $v3 body for POST /api/v3/createTransaction
     * @param array $v2 body for POST /api/v2/createInvoiceLink (used while v3 is not configured)
     */
    public function createPayment(array $v3, array $v2): array
    {
        if ($this->usesV3()) {
            $result = $this->v3('post', '/api/v3/createTransaction', $v3);
            $id = $result['data']['intent_key'] ?? null;
        } else {
            $result = $this->v2('post', '/api/v2/createInvoiceLink', $v2);
            // v2 answers {"url", "invoiceKey", "invoiceId"} (camelCase; reading invoice_id left old rows without their invoice).
            $id = $result['data']['invoiceId'] ?? ($result['data']['invoice_id'] ?? null);
        }

        $url = $result['data']['url'] ?? null;
        if (($result['status'] ?? null) !== 'success' || blank($id) || blank($url)) {
            throw new RuntimeException('Fawaterk did not create the payment link: ' . $this->messageOf($result));
        }

        return ['version' => $this->version(), 'id' => (string) $id, 'url' => $url, 'raw' => $result];
    }

    /**
     * The payment as Fawaterk sees it now.
     * Returns ['paid' => bool, 'status', 'pay_load' => array, 'payment_method', 'transaction_id', 'total', 'currency', 'raw'].
     */
    public function getPayment(string $id, ?string $version = null): array
    {
        $version = $version ?: self::versionOfId($id);

        if ($version === 'v3') {
            $result = $this->v3('post', '/api/v3/getTransactionData', ['intent_key' => $id]);
        } else {
            $result = $this->v2('get', '/api/v2/getInvoiceData/' . rawurlencode($id));
        }

        $data = $result['data'] ?? null;
        if (!is_array($data)) {
            throw new RuntimeException('Fawaterk returned no payment data: ' . $this->messageOf($result));
        }

        $status = strtolower(trim((string) ($data['status_text'] ?? ($data['invoice_status'] ?? ($data['status'] ?? '')))));
        $payLoad = $data['pay_load'] ?? ($data['payload'] ?? ($data['payLoad'] ?? []));
        if (is_string($payLoad)) {
            $payLoad = json_decode($payLoad, true) ?: [];
        }

        return [
            'paid' => (int) ($data['paid'] ?? 0) === 1 || in_array($status, ['paid', 'success'], true),
            'status' => $status,
            'pay_load' => is_array($payLoad) ? $payLoad : [],
            'payment_method' => $data['payment_method'] ?? null,
            'transaction_id' => $data['transaction_id'] ?? ($data['invoice_transaction_id'] ?? null),
            'total' => $data['total'] ?? ($data['total_paid'] ?? null),
            'currency' => $data['currency'] ?? null,
            'raw' => $result,
        ];
    }

    /** The payment methods enabled for the integration (also proves the credentials work). */
    public function paymentMethods(): array
    {
        $result = $this->usesV3()
            ? $this->v3('get', '/api/v3/getTrPaymentmethods')
            : $this->v2('get', '/api/v2/getPaymentmethods');

        return is_array($result['data'] ?? null) ? $result['data'] : [];
    }

    // ------------------------------------------------------------------ webhooks

    /** payment (paid / pending), failed, cancel (expired reference) or refund. */
    public static function webhookKind(array $body): string
    {
        if (isset($body['referenceId'])) {
            return 'cancel';
        }
        if (isset($body['transactionId'], $body['amount'], $body['currency']) && !isset($body['transaction_key']) && !isset($body['transactionKey'])) {
            return 'refund';
        }
        if (isset($body['errorMessage']) || (isset($body['amount']) && !isset($body['status']) && !isset($body['invoice_status']))) {
            return 'failed';
        }

        return 'payment';
    }

    /** True when the webhook was signed with our vendor API key. */
    public function verifyWebhook(array $body): bool
    {
        $key = $this->apiKey();
        if (!$key) {
            return false;
        }

        $sign = fn (string $text) => hash_hmac('sha256', $text, $key);
        $matches = function ($given, string $text) use ($sign) {
            return is_string($given) && $given !== '' && hash_equals($sign($text), strtolower(trim($given)));
        };
        $hashKey = $body['hashKey'] ?? null;

        switch (self::webhookKind($body)) {
            case 'cancel':
                return $matches($hashKey, 'referenceId=' . $body['referenceId'] . '&PaymentMethod=' . ($body['paymentMethod'] ?? ''));

            case 'refund':
                return $matches($hashKey, 'transactionId=' . $body['transactionId'] . '&amount=' . $body['amount'] . '&currency=' . $body['currency']);
        }

        $method = (string) ($body['payment_method'] ?? '');
        if (isset($body['transaction_id'], $body['transaction_key'])) {
            $text = 'TransactionId=' . $body['transaction_id'] . '&TransactionKey=' . $body['transaction_key'] . '&PaymentMethod=' . $method;
            if ($matches($body['transactionHashKey'] ?? null, $text) || $matches($hashKey, $text)) {
                return true;
            }
        }
        if (isset($body['invoice_id'], $body['invoice_key'])) {
            return $matches($hashKey, 'InvoiceId=' . $body['invoice_id'] . '&InvoiceKey=' . $body['invoice_key'] . '&PaymentMethod=' . $method);
        }

        return false;
    }

    // ------------------------------------------------------------------ HTTP

    /** OAuth access token (valid a year; kept for 30 days in the file cache). */
    public function accessToken(bool $fresh = false): string
    {
        $clientId = (string) config('services.fawaterk.client_id');
        $cacheKey = self::TOKEN_CACHE_PREFIX . sha1($this->baseUrl() . '|' . $clientId);
        $cache = Cache::store('file');

        if (!$fresh && ($token = $cache->get($cacheKey))) {
            return $token;
        }

        $response = $this->http()->asJson()->post($this->baseUrl() . '/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $clientId,
            'client_secret' => (string) config('services.fawaterk.client_secret'),
        ]);
        $token = $response->json('access_token');
        if (!$response->successful() || blank($token)) {
            throw new RuntimeException('Fawaterk OAuth failed (HTTP ' . $response->status() . '): ' . $this->messageOf($response->json() ?? $response->body()));
        }

        $seconds = (int) ($response->json('expires_in') ?: 86400);
        $cache->put($cacheKey, $token, max(60, min($seconds - 3600, 30 * 86400)));

        return $token;
    }

    private function v3(string $method, string $path, array $data = []): array
    {
        $send = fn (bool $fresh) => $this->http()->withToken($this->accessToken($fresh))->asJson()->{$method}($this->baseUrl() . $path, $data);

        $response = $send(false);
        if ($response->status() === 401) {
            $response = $send(true); // token revoked or credentials changed
        }

        return $this->decode($response, $path);
    }

    private function v2(string $method, string $path, array $data = []): array
    {
        $key = $this->apiKey();
        if (!$key) {
            throw new RuntimeException('FAWATERK_API_KEY is not set in .env');
        }

        $response = $this->http()->withToken($key)->asJson()->{$method}($this->baseUrl() . $path, $method === 'get' ? null : $data);

        return $this->decode($response, $path);
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(10)->timeout(30);
    }

    private function decode(Response $response, string $path): array
    {
        $json = $response->json();
        if (!$response->successful() || !is_array($json)) {
            throw new RuntimeException("Fawaterk {$path} failed (HTTP {$response->status()}): " . $this->messageOf($json ?? $response->body()));
        }

        return $json;
    }

    private function messageOf($result): string
    {
        if (is_array($result)) {
            $message = $result['message'] ?? ($result['error_description'] ?? ($result['error'] ?? null));
            if (is_array($message)) {
                $message = json_encode($message, JSON_UNESCAPED_UNICODE);
            }
            if (filled($message)) {
                $errors = isset($result['errors']) ? ' ' . json_encode($result['errors'], JSON_UNESCAPED_UNICODE) : '';
                return mb_substr($message . $errors, 0, 500);
            }
            $result = json_encode($result, JSON_UNESCAPED_UNICODE);
        }

        return mb_substr(trim(strip_tags((string) $result)), 0, 500) ?: 'empty response';
    }
}
