<?php

namespace Modules\Courses\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\Cart\Models\Cart;
use Modules\Courses\Models\Coupon;
use Modules\Courses\Services\FawaterkPayments;
use Illuminate\Support\Facades\Log;
use Throwable;

class CreateCartInvoiceController extends Controller
{
    /**
     * Create a Fawaterak checkout link for the student's entire cart.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function __invoke(Request $request, FawaterkPayments $payments)
    {
        $student = $request->user();
        if (!$student) {
            return res_data('Student not found', 'failed', 404);
        }

        $currency = $request->input('currency') ?: 'SAR';

        // Fetch all cart items
        $cartItems = Cart::where('student_id', $student->id)->get();

        if ($cartItems->isEmpty()) {
            return res_data('Cart is empty', 'failed', 400);
        }

        try {
            $items = [];
            $bought = [];
            $calculatedTotal = 0;

            foreach ($cartItems as $item) {
                if ($item->type === 'rounds') {
                    $item->load('round');
                    $name = $item->round->name ?? 'Course';
                    $price = $item->round->price ?? 0;
                } else {
                    $item->load('store');
                    $name = $item->store->title ?? 'Product';
                    $price = $item->store->price ?? 0;
                }

                $items[] = ['name' => $name, 'price' => $price, 'quantity' => $item->quantity];
                // What this payment is for (activated once paid, even if the cart changes meanwhile).
                $bought[] = ['type' => $item->type, 'item_id' => (int) $item->item_id, 'quantity' => (int) $item->quantity];
                $calculatedTotal += (floatval($price) * intval($item->quantity));
            }

            // Secure Internal Discount Calculation
            $discount = 0;
            $couponCode = $request->input('copounData.code');
            if ($couponCode) {
                $couponCode = strtoupper($couponCode);
                $coupon = Coupon::where('code', $couponCode)
                    ->where('is_active', true)
                    ->where('target', 'store')
                    ->first();

                if ($coupon && $coupon->isValidFor('store')) {
                    // Never more than the cart total (a fixed coupon bigger than the order).
                    $discount = min($coupon->getDiscountAmount($calculatedTotal), $calculatedTotal);
                    Log::info("[PayCart] Applied internal discount for coupon $couponCode: $discount");
                } else {
                    Log::warning("[PayCart] Invalid or expired coupon used: $couponCode");
                }
            }

            $nameParts = preg_split('/\s+/', trim($student->name ?: 'Customer'));

            $checkout = $payments->checkout([
                'student_id' => $student->id,
                'round_id' => null,
                'type' => 'cart',
                'currency' => $currency,
                'platform' => $request->input('platform', 'web'),
                'order_id' => 'CART-' . time() . '-' . $student->id,
                'items' => $items,
                'discount' => $discount,
                'coupon_code' => $couponCode,
                'customer' => [
                    'first_name' => $nameParts[0],
                    'last_name' => count($nameParts) > 1 ? implode(' ', array_slice($nameParts, 1)) : '.',
                    'email' => $student->email ?? null,
                    'phone' => $student->phone ?: 'n/a',
                ],
                'cart' => $bought,
            ]);

            return res_data([
                'url' => $checkout['url'],
                'invoice_id' => $checkout['invoice_id'],
            ], 'success', 200);

        } catch (Throwable $e) {
            Log::error('Cart Invoice Error: ' . $e->getMessage(), [
                'student_id' => $student->id
            ]);
            return res_data($e->getMessage(), 'failed', 500);
        }
    }
}
