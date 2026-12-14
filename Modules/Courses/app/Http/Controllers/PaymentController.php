<?php

namespace Modules\Courses\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Courses\Services\FawaterkPayments;

class PaymentController extends Controller
{
    private $apiKey;
    private $baseUrl;

    public function __construct()
    {
        $this->apiKey = config('services.myfatoorah.api_key');
        // Ensure base URL doesn't have a trailing slash
        $this->baseUrl = rtrim(config('services.myfatoorah.base_url'), '/');
    }

    /**
     * Create a payment session (InitiateSession)
     * This is used to initialize the embedded payment form
     */
    public function initiateSession(Request $request)
    {
        try {
            $url = "{$this->baseUrl}/v2/InitiateSession";

            // Send empty object {} as body
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$this->apiKey}",
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->post($url, (object)[]);

            $data = $response->json();

            if (!isset($data['IsSuccess']) || !$data['IsSuccess']) {
                Log::error("MyFatoorah initiateSession error response: " . json_encode($data));
                return res_data($data['Message'] ?? 'Failed to initiate session', 'failed', 400);
            }

            return res_data($data['Data'], 'success', 200);
        } catch (\Exception $e) {
            Log::error("MyFatoorah initiateSession exception: " . $e->getMessage());
            return res_data('An error occurred while initiating session', 'failed', 500);
        }
    }

    /**
     * Initiate Payment (SendPayment)
     * Redirects users to the payment gateway
     */
    public function initiatePayment(Request $request)
    {
        try {
            $url = "{$this->baseUrl}/v2/SendPayment";
            $payload = [
                'PaymentMethodId' => 0, // 0 = All payment methods
                'InvoiceValue' => $request->amount,
                'CustomerName' => $request->customerName,
                'CustomerEmail' => $request->customerEmail ?? 'noreply@example.com',
                'CustomerMobile' => $request->customerPhone,
                'DisplayCurrencyIso' => 'KWD',
                'MobileCountryCode' => '+965',
                'CallBackUrl' => config('app.url') . '/payment/callback',
                'ErrorUrl' => config('app.url') . '/payment/failed',
                'Language' => 'AR',
                'CustomerReference' => $request->orderId,
                'InvoiceItems' => [
                    [
                        'ItemName' => $request->description ?? 'Payment',
                        'Quantity' => 1,
                        'UnitPrice' => $request->amount,
                    ],
                ],
                'UserDefinedField' => json_encode(array_merge([
                    'orderId' => $request->orderId,
                    'orderType' => $request->orderType,
                ], $request->metadata ?? [])),
            ];

            $response = Http::withHeaders([
                'Authorization' => "Bearer {$this->apiKey}",
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->post($url, $payload);

            $data = $response->json();

            if (!isset($data['IsSuccess']) || !$data['IsSuccess']) {
                Log::error("MyFatoorah initiatePayment error response: " . json_encode($data));
                throw new \Exception($data['Message'] ?? 'فشل في إنشاء الفاتورة');
            }

            return res_data([
                'invoiceId' => $data['Data']['InvoiceId'],
                'invoiceURL' => $data['Data']['InvoiceURL'],
                'customerReference' => $request->orderId,
            ], 'success', 200);
        } catch (\Exception $e) {
            Log::error("MyFatoorah initiatePayment error: " . $e->getMessage());
            return res_data($e->getMessage(), 'failed', 400);
        }
    }

    /**
     * Get Payment Status
     * Checks the status of a transaction
     */
    public function getPaymentStatus(Request $request)
    {
        try {
            $url = "{$this->baseUrl}/v2/GetPaymentStatus";
            $paymentId = $request->paymentId;
            $keyType = $request->keyType ?? 'PaymentId';

            $payload = [
                'Key' => $paymentId,
                'KeyType' => $keyType,
            ];

            $response = Http::withHeaders([
                'Authorization' => "Bearer {$this->apiKey}",
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])->post($url, $payload);

            $data = $response->json();

            if (!isset($data['IsSuccess']) || !$data['IsSuccess']) {
                Log::error("MyFatoorah getPaymentStatus error response: " . json_encode($data));
                throw new \Exception($data['Message'] ?? 'فشل في جلب حالة الدفع');
            }

            $paymentData = $data['Data'];
            $invoiceStatus = $paymentData['InvoiceStatus'];

            $metadata = [];
            try {
                $metadata = json_decode($paymentData['UserDefinedField'] ?? '{}', true);
            } catch (\Exception $e) {
                Log::warning("Failed to parse UserDefinedField");
            }

            return res_data([
                'isPaid' => $invoiceStatus === 'Paid',
                'status' => $invoiceStatus,
                'invoiceId' => $paymentData['InvoiceId'],
                'invoiceReference' => $paymentData['InvoiceReference'],
                'customerReference' => $paymentData['CustomerReference'],
                'amount' => $paymentData['InvoiceValue'],
                'paidAmount' => $paymentData['InvoiceTransactions'][0]['TransactionValue'] ?? 0,
                'paymentMethod' => $paymentData['InvoiceTransactions'][0]['PaymentGateway'] ?? '',
                'transactionId' => $paymentData['InvoiceTransactions'][0]['TransactionId'] ?? '',
                'metadata' => $metadata,
                'rawData' => $paymentData,
            ], 'success', 200);
        } catch (\Exception $e) {
            Log::error("MyFatoorah getPaymentStatus error: " . $e->getMessage());
            return res_data($e->getMessage(), 'failed', 400);
        }
    }

    public function createMyFatoorahSession(Request $request)
    {
        $apiURL = "{$this->baseUrl}/v2/SendPayment";
        $apiKey = $this->apiKey;

        $postData = [
            'CustomerName'       => $request->customerName ?? 'Guest User',
            'NotificationOption' => 'LNK', // 'LNK' for link, 'ALL' for SMS/Email
            'InvoiceValue'       => $request->amount ?? 10,
            'DisplayCurrencyIso' => 'KWD',
            'CallBackUrl'        => route('myfatoorah.callback'),
            'ErrorUrl'           => route('myfatoorah.error'),
            'Language'           => 'ar',
            'CustomerReference'  => $request->orderId ?? uniqid(),
        ];

        $response = Http::withToken($apiKey)->post($apiURL, $postData);

        if ($response->successful()) {
            $data = $response->json();
            if (isset($data['IsSuccess']) && $data['IsSuccess']) {
                return redirect($data['Data']['InvoiceURL']);
            }
            return res_data($data['Message'] ?? 'Payment initiation failed.', 'failed', 400);
        }

        return res_data('Payment request failed.', 'failed', 500);
    }

    /**
     * Send Payment (SendPayment)
     * Direct integration version based on user requirements
     */
    public function sendPayment(Request $request)
    {
        try {
            $url = "https://apitest.myfatoorah.com/v2/SendPayment";

            $payload = [
                'CustomerName'       => $request->CustomerName ?? 'Ahmed Mohamed',
                'NotificationOption' => $request->NotificationOption ?? 'LNK',
                'InvoiceValue'       => $request->InvoiceValue ?? '100',
                'DisplayCurrencyIso' => $request->DisplayCurrencyIso ?? 'SAR',
                'CallBackUrl'        => $request->CallBackUrl ?? config('app.url') . '/api/payment/callback',
                'ErrorUrl'           => $request->ErrorUrl ?? config('app.url') . '/api/payment/failed',
                'Language'           => $request->Language ?? 'ar',
                'CustomerEmail'      => $request->CustomerEmail ?? 'customer@example.com',
                'MobileCountryCode'  => $request->MobileCountryCode ?? '+966',
                'CustomerMobile'     => $request->CustomerMobile ?? '500000000'
            ];

            $response = Http::withHeaders([
                'Accept'       => 'application/json',
                'Content-Type' => 'application/json',
                'Authorization' => "Bearer SK_KWT_vVZlnnAqu8jRByOWaRPNId4ShzEDNt256dvnjebuyzo52dXjAfRx2ixW5umjWSUx",
            ])->post($url, $payload);

            $data = $response->json();

            if ($response->successful() && isset($data['IsSuccess']) && $data['IsSuccess']) {
                return res_data($data, 'success', 200);
            }

            Log::error("MyFatoorah sendPayment error response: " . json_encode($data));
            return res_data($data['Message'] ?? ($data['ValidationErrors'][0]['Error'] ?? 'Payment initiation failed'), 'failed', $response->status() == 200 ? 400 : $response->status());
        } catch (\Exception $e) {
            Log::error("MyFatoorah sendPayment exception: " . $e->getMessage());
            return res_data('An error occurred while sending payment: ' . $e->getMessage(), 'failed', 500);
        }
    }
    /**
     * Fawaterk sends the student here after paying (also used for "pending" methods such as Fawry).
     * The payment is checked with Fawaterk and activated if paid (the webhook does the same; whichever comes first).
     */
    public function paymentCallback(Request $request, FawaterkPayments $payments)
    {
        Log::info("Fawaterak paymentCallback hit", $request->query());
        [$frontendRedirect, $platform] = $payments->handleReturn($request, false);

        return view('courses::payment.success', compact('frontendRedirect', 'platform'));
    }

    /** Fawaterk sends the student here when the payment failed. */
    public function paymentFailed(Request $request, FawaterkPayments $payments)
    {
        [$frontendRedirect, $platform] = $payments->handleReturn($request, true);

        return view('courses::payment.failed', compact('frontendRedirect', 'platform'));
    }
}
