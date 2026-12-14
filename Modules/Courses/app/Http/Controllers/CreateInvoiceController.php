<?php

namespace Modules\Courses\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Courses\Http\Requests\CreateInvoiceRequest;
use Modules\Courses\Models\Coupon;
use Modules\Courses\Services\FawaterkPayments;
use Illuminate\Support\Facades\Log;
use Throwable;

class CreateInvoiceController extends Controller
{
    /**
     * Create a Fawaterak checkout link for a single course (round).
     *
     * @param CreateInvoiceRequest $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function __invoke(CreateInvoiceRequest $request, FawaterkPayments $payments)
    {
        $orderData = $request->validated();
        $userData = $orderData['userData'] ?? [];
        $currency = !empty($orderData['currency']) ? $orderData['currency'] : 'SAR';

        try {
            $items = [];
            foreach ($orderData['items'] as $item) {
                $items[] = [
                    'name' => $item['productData']['name'] ?? 'Course',
                    'price' => $item['priceAfterDiscount'] ?? 0,
                    'quantity' => $item['quantity'] ?? 1,
                ];
            }

            // The frontend already applied the coupon to the prices; the code is kept so its use is counted once paid.
            $couponCode = $orderData['copounData']['code'] ?? null;
            if ($couponCode) {
                $couponCode = strtoupper($couponCode);
                $coupon = Coupon::findForRound($couponCode, $orderData['round_id']);
                if (!$coupon || !$coupon->is_active || !$coupon->isValidFor('rounds', $orderData['round_id'])) {
                    Log::warning("[Invoice] Coupon $couponCode is invalid or expired.");
                    $couponCode = null;
                }
            }

            $nameParts = preg_split('/\s+/', trim($userData['full_name'] ?? ''));

            $checkout = $payments->checkout([
                'student_id' => $orderData['student_id'],
                'round_id' => $orderData['round_id'],
                'type' => 'single',
                'currency' => $currency,
                'platform' => $request->input('platform', 'web'),
                'order_id' => 'ORD-' . time() . '-' . ($orderData['student_id'] ?? '0'),
                'items' => $items,
                'discount' => 0,
                'coupon_code' => $couponCode,
                'customer' => [
                    'first_name' => ($nameParts[0] ?? '') !== '' ? $nameParts[0] : 'Customer',
                    'last_name' => count($nameParts) > 1 ? implode(' ', array_slice($nameParts, 1)) : '.',
                    'email' => $userData['email'] ?? null,
                    'phone' => $userData['phone'] ?? '',
                ],
                'v2_extra' => ['regionPrice' => $orderData['regionPrice'] ?? 0],
            ]);

            return res_data([
                'url' => $checkout['url'],
                'invoice_id' => $checkout['invoice_id'],
            ], 'success', 200);

        } catch (Throwable $e) {
            Log::error('Invoice Creation Error: ' . $e->getMessage(), [
                'student_id' => $orderData['student_id'] ?? null
            ]);
            return res_data($e->getMessage(), 'failed', 500);
        }
    }
}
