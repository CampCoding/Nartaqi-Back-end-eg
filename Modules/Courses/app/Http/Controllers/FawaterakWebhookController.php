<?php

namespace Modules\Courses\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\Courses\Services\FawaterkPayments;
use Throwable;

class FawaterakWebhookController extends Controller
{
    /**
     * Every Fawaterak webhook (paid / pending / failed / cancel / refund).
     * Register this URL in Fawaterk → Integrations for the webhook, failed webhook, cancellation webhook and refund webhook.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function __invoke(Request $request, FawaterkPayments $payments)
    {
        try {
            [$status, $body] = $payments->handleWebhook($request->all());

            return response()->json($body, $status);
        } catch (Throwable $e) {
            Log::error("[Fawaterak Webhook Error] " . $e->getMessage(), [
                'exception' => $e,
                'request_body' => $request->all()
            ]);

            return response()->json([
                "success" => false,
                "message" => "Server error"
            ], 500);
        }
    }

    /**
     * Older return page (same as /api/payment/success): checks the payment and activates it if paid.
     *
     * @param Request $request
     * @return \Illuminate\Contracts\View\View
     */
    public function successCallback(Request $request, FawaterkPayments $payments)
    {
        [$frontendRedirect, $platform] = $payments->handleReturn($request, false);

        return view('courses::payment.success', compact('frontendRedirect', 'platform'));
    }
}
