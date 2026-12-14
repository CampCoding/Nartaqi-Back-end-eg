<?php

namespace Modules\Courses\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Authentication\Models\Student;
use Modules\Cart\Models\Cart;
use Modules\Courses\Models\Coupon;
use Modules\Courses\Models\PaymentTransaction;
use Modules\Courses\Models\Rounds;
use Modules\Courses\Models\UserRounds;
use Modules\Store\Models\Store;
use Modules\Store\Models\StudentBook;
use Throwable;

require_once base_path('Modules/Authentication/smsfile.php');

/**
 * Online payments through Fawaterk: checkout link, webhooks, the student's return, and activation.
 *
 * A payment is activated only after Fawaterk's API confirms it is paid (a webhook body alone is never trusted;
 * a correctly signed webhook is enough only when the API cannot be reached). Activation runs once per payment,
 * whichever of the webhook or the return page arrives first. What was bought (student, course, cart items, coupon)
 * comes from our own payment_transactions row, written before the student is sent to Fawaterk.
 */
class FawaterkPayments
{
    /** Gateway statuses that end an unpaid attempt. */
    private const FINAL_UNPAID = ['failed', 'expired', 'canceled', 'cancelled', 'declined', 'refunded'];

    public function __construct(private FawaterkClient $client)
    {
    }

    // ------------------------------------------------------------------ checkout

    /**
     * Saves the attempt, then gets the checkout link from Fawaterk.
     *
     * $order: student_id, round_id (null for a cart), type (single|cart), currency, platform, order_id,
     *         items [[name, price, quantity]], discount (amount off the items total), coupon_code,
     *         customer [first_name, last_name, email, phone], cart (what the cart held: [[type, item_id, quantity]]),
     *         v2_extra (extra fields for the old v2 body).
     *
     * @return array ['url', 'invoice_id', 'reference']
     */
    public function checkout(array $order): array
    {
        $items = array_map(fn ($i) => [
            'name' => (string) $i['name'],
            'price' => round((float) $i['price'], 2),
            'quantity' => max(1, (int) $i['quantity']),
        ], $order['items']);

        $itemsTotal = round(array_sum(array_map(fn ($i) => $i['price'] * $i['quantity'], $items)), 2);
        $discount = round(min(max((float) ($order['discount'] ?? 0), 0), $itemsTotal), 2);
        $total = round($itemsTotal - $discount, 2);
        $currency = ($order['currency'] ?? null) ?: 'SAR';
        $platform = ($order['platform'] ?? null) ?: 'web';
        $couponCode = filled($order['coupon_code'] ?? null) ? strtoupper($order['coupon_code']) : null;

        $payLoad = [
            'orderId' => $order['order_id'],
            'student_id' => $order['student_id'],
            'round_id' => $order['round_id'] ?? null,
            'coupon_code' => $couponCode,
            'type' => $order['type'],
            'currency' => $currency,
            'platform' => $platform,
            'site' => self::siteKey(),
        ];

        $transaction = PaymentTransaction::create([
            'invoice_id' => null,
            'student_id' => $order['student_id'],
            'payment_method' => 'Fawaterak',
            'amount' => $total,
            'currency' => $currency,
            'status' => 'pending',
            'type' => $order['type'],
            'round_id' => $order['round_id'] ?? null,
            'pay_load' => $payLoad + (isset($order['cart']) ? ['items' => array_values($order['cart'])] : []),
            'raw_response' => ['api_version' => $this->client->version()],
        ]);

        $gatewayPayLoad = $payLoad + ['ref' => $transaction->id];
        $base = rtrim(url('/'), '/');
        $back = http_build_query(['ref' => $transaction->id, 'platform' => $platform]);

        $customer = $order['customer'];
        $v3 = [
            'cartItems' => $items,
            'cartTotal' => $itemsTotal,
            'currency' => $currency,
            'customer' => array_filter([
                'first_name' => $customer['first_name'],
                'last_name' => $customer['last_name'],
                'email' => $customer['email'] ?? null,
                'phone' => $customer['phone'] ?? null,
                'address' => 'N/A',
                'customer_unique_id' => (string) $order['student_id'],
            ], 'filled'),
            'pay_load' => $gatewayPayLoad,
            'redirectionUrls' => [
                'successUrl' => "{$base}/api/payment/success?{$back}",
                'failUrl' => "{$base}/api/payment/failed?{$back}",
                'pendingUrl' => "{$base}/api/payment/success?{$back}&pending=1",
                'backUrl' => $this->frontendUrlFor($transaction),
                'webhookUrl' => "{$base}/api/payment/fawaterk/webhook",
            ],
            'tr_number' => (string) $order['order_id'],
            'sendEmail' => true,
            'sendSMS' => false,
        ];
        if ($discount > 0) {
            $v3['discountData'] = ['type' => 'literal', 'value' => $discount];
        }

        // Same body as before the move to v3 (used until the OAuth credentials are set).
        $v2Items = array_map(fn ($i) => ['name' => $i['name'], 'price' => strval($i['price']), 'quantity' => strval($i['quantity'])], $items);
        if ($discount > 0) {
            $v2Items[] = ['name' => 'خصم كود: ' . $couponCode, 'price' => '-' . strval($discount), 'quantity' => '1'];
        }
        $v2 = [
            'cartItems' => $v2Items,
            'cartTotal' => $total,
            'customer' => [
                'first_name' => $customer['first_name'],
                'last_name' => $customer['last_name'],
                'phone' => ($customer['phone'] ?? null) ?: 'n/a',
                'address' => 'N/A',
            ],
            'currency' => $currency,
            'payLoad' => $gatewayPayLoad,
            'sendEmail' => true,
            'sendSMS' => false,
        ] + ($order['v2_extra'] ?? []);

        try {
            $created = $this->client->createPayment($v3, $v2);
        } catch (Throwable $e) {
            $this->record($transaction, ['create_error' => ['error' => $e->getMessage()]], 'failed');
            throw $e;
        }

        $transaction->update([
            'invoice_id' => $created['id'],
            'raw_response' => $created['raw'] + ['api_version' => $created['version']],
        ]);

        return ['url' => $created['url'], 'invoice_id' => $created['id'], 'reference' => $transaction->id];
    }

    // ------------------------------------------------------------------ confirmation

    /**
     * Asks Fawaterk about the payment; when it is paid, activates what was bought (once).
     *
     * @param PaymentTransaction|string $target our row, or Fawaterk's id (intent_key / invoice_id)
     * @param string $event   raw_response entry to save $data under (webhook_update, payment_callback...)
     * @param bool   $signedPaid a correctly signed webhook said "paid" (trusted only when the API cannot be reached)
     */
    public function confirm(PaymentTransaction|string $target, string $event, array $data = [], bool $signedPaid = false, array $signedPayLoad = []): ?PaymentTransaction
    {
        $transaction = $target instanceof PaymentTransaction ? $target : $this->findByGatewayId($target);
        $gatewayId = $transaction ? $transaction->invoice_id : $target;
        if (blank($gatewayId)) {
            return $transaction; // the checkout link was never created
        }

        $version = $transaction ? (((array) $transaction->raw_response)['api_version'] ?? null) : null;
        $payment = null;
        try {
            $payment = $this->client->getPayment((string) $gatewayId, $version);
        } catch (Throwable $e) {
            Log::warning("[Fawaterk] Could not check payment {$gatewayId}: " . $e->getMessage());
        }
        $paid = $payment ? $payment['paid'] : $signedPaid;

        if (!$transaction) {
            if (!$paid) {
                return null;
            }
            $transaction = $this->transactionFromGateway((string) $gatewayId, ($payment['pay_load'] ?? []) ?: $signedPayLoad, $payment, $data);
            if (!$transaction) {
                return null;
            }
        }

        $status = null;
        if (!$paid && $payment && in_array($payment['status'], self::FINAL_UNPAID, true)) {
            $status = $payment['status'] === 'cancelled' ? 'canceled' : $payment['status'];
        }
        $this->record($transaction, [
            $event => $data,
            'verification' => $payment['raw'] ?? null,
            'gateway_transaction_id' => $this->gatewayTransactionId($data, $payment),
        ], $status);

        if ($paid) {
            $this->fulfill($transaction, $event);
        }

        return $transaction->refresh();
    }

    /** The student came back from Fawaterk. Returns [frontend page to send them to, platform]. */
    public function handleReturn(Request $request, bool $failed): array
    {
        $query = $request->query();
        $transaction = null;

        try {
            $transaction = $this->findForReturn($query);
            $gatewayId = $transaction?->invoice_id ?: ($query['invoice_id'] ?? ($query['invoiceId'] ?? ($query['transaction_key'] ?? ($query['intent_key'] ?? null))));

            if ($failed) {
                // Check it really is unpaid (the student may have paid on a second try), then mark it failed.
                if ($transaction && ($transaction = $this->confirm($transaction, 'failed_redirect', $query)) && !$this->isPaid($transaction)) {
                    $this->record($transaction, [], 'failed');
                }
            } elseif ($transaction || filled($gatewayId)) {
                $transaction = $this->confirm($transaction ?: (string) $gatewayId, 'payment_callback', ['query' => $query]) ?? $transaction;
            }
        } catch (Throwable $e) {
            Log::error('[Fawaterk return] ' . $e->getMessage(), ['query' => $query]);
        }

        $platform = $request->query('platform') ?: ((array) ($transaction?->pay_load))['platform'] ?? 'web';

        return [$this->frontendUrlFor($transaction), $platform];
    }

    // ------------------------------------------------------------------ webhooks

    /** Every Fawaterk webhook (paid / pending / failed / cancel / refund). Returns [HTTP status, body]. */
    public function handleWebhook(array $body): array
    {
        if (!$body) {
            return [400, ['success' => false, 'message' => 'Invalid JSON']];
        }

        $kind = FawaterkClient::webhookKind($body);
        $signed = $this->client->verifyWebhook($body);
        if (!$signed) {
            Log::warning("[Fawaterk Webhook] Wrong or missing signature ({$kind})", ['body' => $body]);
            if (config('services.fawaterk.verify_webhooks', true)) {
                return [401, ['success' => false, 'message' => 'Invalid signature']];
            }
        }

        Log::info("[Fawaterk Webhook] {$kind}", $body);

        switch ($kind) {
            case 'failed':
                if ($transaction = $this->findFromBody($body, ['transaction_key', 'invoice_id', 'transactionKey'])) {
                    $this->record($transaction, ['failed_webhook' => $body, 'gateway_transaction_id' => $this->gatewayTransactionId($body)], 'failed');
                }
                break;

            case 'cancel':
                if ($transaction = $this->findFromBody($body, ['transactionKey', 'transactionId'])) {
                    $status = str_contains(strtolower((string) ($body['status'] ?? '')), 'expir') ? 'expired' : 'canceled';
                    $this->record($transaction, ['cancel_webhook' => $body], $status);
                }
                break;

            case 'refund':
                if ($transaction = $this->findRefunded((string) $body['transactionId'])) {
                    $this->record($transaction, ['refund_webhook' => $body], 'refunded', true);
                    Log::info("[Fawaterk Webhook] Payment {$transaction->id} refunded ({$body['amount']} {$body['currency']}); the enrollment is left as is.");
                } else {
                    Log::warning('[Fawaterk Webhook] Refund for an unknown transaction ' . $body['transactionId']);
                }
                break;

            default:
                $id = (string) ($body['transaction_key'] ?? ($body['invoice_id'] ?? ''));
                $status = strtolower(trim((string) ($body['status'] ?? ($body['invoice_status'] ?? ''))));
                if ($id === '' || $status === '') {
                    return [400, ['success' => false, 'message' => 'Missing data']];
                }

                $transaction = $this->findFromBody($body, ['transaction_key', 'invoice_id']);
                if ($status === 'paid') {
                    $this->confirm($transaction ?? $id, 'webhook_update', $body, $signed, $this->decodePayLoad($body['pay_load'] ?? null));
                } elseif ($transaction) {
                    $this->record($transaction, ['webhook_update' => $body, 'gateway_transaction_id' => $this->gatewayTransactionId($body)],
                        $status === 'pending' ? null : $status);
                }
        }

        return [200, ['success' => true]];
    }

    // ------------------------------------------------------------------ activation

    /** Marks the payment paid and gives the student what they bought. Runs once per payment. */
    private function fulfill(PaymentTransaction $transaction, string $source): void
    {
        $notify = [];

        DB::transaction(function () use ($transaction, $source, &$notify) {
            $row = PaymentTransaction::whereKey($transaction->id)->lockForUpdate()->first();
            $raw = (array) $row->raw_response;
            if (!empty($raw['fulfilled'])) {
                return; // the webhook and the return page can both arrive; the first one did it
            }

            // Paid but never activated here: an older attempt handled by the previous code. Don't renew or
            // re-read the cart for those (the cart may hold new, unpaid items by now).
            $wasPaid = $this->isPaid($row);
            $payLoad = (array) $row->pay_load;
            $studentId = (int) ($row->student_id ?: ($payLoad['student_id'] ?? 0));
            $paymentId = (string) $row->invoice_id;
            $done = [];

            if (!$studentId) {
                Log::error("[Fawaterk] Paid payment {$row->id} has no student");
            } elseif ($row->type === 'cart' || ($payLoad['type'] ?? null) === 'cart') {
                $items = $payLoad['items'] ?? null;
                $snapshot = is_array($items);
                if (!$snapshot && !$wasPaid) {
                    $items = Cart::where('student_id', $studentId)->get(['type', 'item_id', 'quantity'])->toArray();
                }

                foreach ((array) $items as $item) {
                    if (($item['type'] ?? null) === 'rounds') {
                        $result = $this->enroll($studentId, (int) $item['item_id'], $paymentId, !$wasPaid);
                        $done[] = ['round_id' => (int) $item['item_id'], 'result' => $result];
                        if (in_array($result, ['enrolled', 'renewed'], true)) {
                            $notify[] = [$studentId, (int) $item['item_id']];
                        }
                    } elseif (($item['type'] ?? null) === 'books') {
                        $this->giveBooks($studentId, (int) $item['item_id'], $paymentId);
                        $done[] = ['store_id' => (int) $item['item_id'], 'result' => 'books_added'];
                    }
                }

                if ($snapshot) {
                    foreach ($items as $item) {
                        Cart::where('student_id', $studentId)->where('type', $item['type'] ?? null)->where('item_id', $item['item_id'] ?? null)->delete();
                    }
                } elseif (!$wasPaid) {
                    Cart::where('student_id', $studentId)->delete();
                }
            } else {
                $roundId = (int) ($row->round_id ?: ($payLoad['round_id'] ?? 0));
                if ($roundId) {
                    $result = $this->enroll($studentId, $roundId, $paymentId, !$wasPaid);
                    $done[] = ['round_id' => $roundId, 'result' => $result];
                    if (in_array($result, ['enrolled', 'renewed'], true)) {
                        $notify[] = [$studentId, $roundId];
                    }
                } else {
                    Log::error("[Fawaterk] Paid payment {$row->id} has no course");
                }
            }

            if (!$wasPaid) {
                $this->useCoupon($row, $payLoad);
            }

            $raw['fulfilled'] = ['at' => now()->toDateTimeString(), 'by' => $source, 'result' => $done];
            $row->update(['status' => 'paid', 'raw_response' => $raw]);
            Log::info("[Fawaterk] Payment {$row->id} ({$paymentId}) activated by {$source}", $done);
        });

        foreach ($notify as [$studentId, $roundId]) {
            $this->sendNotification($studentId, $roundId);
        }
    }

    /** enrolled / renewed / already_enrolled / not_renewed */
    private function enroll(int $studentId, int $roundId, string $paymentId, bool $renew): string
    {
        $lock = UserRounds::enrollmentLock($studentId, $roundId);
        try {
            $locked = (bool) $lock->block(10);
        } catch (LockTimeoutException $e) {
            $locked = false;
        }

        try {
            $rows = UserRounds::where('student_id', $studentId)->where('round_id', $roundId)->get();
            if ($rows->isEmpty()) {
                UserRounds::create([
                    'student_id' => $studentId,
                    'round_id' => $roundId,
                    'status' => 'active',
                    'end_date' => now()->addYears(1),
                    'day' => now()->toDateString(),
                    'time' => now()->toTimeString(),
                    'payment_id' => $paymentId,
                ]);
                return 'enrolled';
            }

            $keep = UserRounds::keeperOf($rows);
            if ($keep->isCurrent()) {
                if (blank($keep->payment_id)) {
                    $keep->update(['payment_id' => $paymentId]);
                }
                return 'already_enrolled';
            }
            if (!$renew) {
                return 'not_renewed';
            }

            $keep->update(['status' => 'active', 'end_date' => now()->addYears(1), 'payment_id' => $paymentId]);
            return 'renewed';
        } finally {
            if ($locked) {
                $lock->release();
            }
        }
    }

    private function giveBooks(int $studentId, int $storeItemId, string $paymentId): void
    {
        $storeItem = Store::with('books')->find($storeItemId);
        if (!$storeItem) {
            return;
        }

        $booksCount = $storeItem->books->count();
        foreach ($storeItem->books as $index => $book) {
            $exists = StudentBook::where('student_id', $studentId)
                ->where('store_id', $storeItemId)
                ->where('book_url', $book->book_url)
                ->first();

            if ($exists) {
                $exists->update(['payment_id' => $paymentId]);
                continue;
            }

            StudentBook::create([
                'student_id' => $studentId,
                'store_id' => $storeItemId,
                'book_name' => $booksCount > 1 ? $storeItem->title . ' - كتاب ' . ($index + 1) : $storeItem->title,
                'book_url' => $book->book_url,
                'payment_id' => $paymentId,
            ]);
        }
    }

    private function useCoupon(PaymentTransaction $row, array $payLoad): void
    {
        $code = strtoupper(trim((string) ($payLoad['coupon_code'] ?? '')));
        if ($code === '') {
            return;
        }

        try {
            $coupon = $row->round_id
                ? Coupon::findForRound($code, $row->round_id)
                : Coupon::where('code', $code)->where('target', 'store')->first();
            if ($coupon) {
                $coupon->increment('used_count');
            } else {
                Log::warning("[Fawaterk] Coupon {$code} not found for payment {$row->id}");
            }
        } catch (Throwable $e) {
            Log::error('[Fawaterk] Could not count the coupon use: ' . $e->getMessage());
        }
    }

    private function sendNotification(int $studentId, int $roundId): void
    {
        try {
            $student = Student::find($studentId);
            $round = Rounds::find($roundId);
            if ($student && $round) {
                sendWawpMessage($student->phone, "تم تفعيل اشتراكك في دورة: {$round->name} .. لمعرفة كيفية متابعة الدورة من خلال المنصة شاهد الفيديو التعريفي https://www.youtube.com/watch?v=dqwkvk7JU_I");
            }
        } catch (Throwable $e) {
            Log::error('[Fawaterk SMS Error] ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------ helpers

    /** Saves gateway responses on the row; $status is applied unless the payment is already paid ($evenIfPaid for refunds). */
    private function record(PaymentTransaction $transaction, array $entries, ?string $status = null, bool $evenIfPaid = false): void
    {
        DB::transaction(function () use ($transaction, $entries, $status, $evenIfPaid) {
            $row = PaymentTransaction::whereKey($transaction->id)->lockForUpdate()->first();
            $raw = (array) $row->raw_response;
            foreach ($entries as $key => $value) {
                if ($value !== null && $value !== []) {
                    $raw[$key] = $value;
                }
            }

            $changes = ['raw_response' => $raw];
            if ($status && ($evenIfPaid || !$this->isPaid($row))) {
                $changes['status'] = $status;
            }
            $row->update($changes);
        });

        $transaction->refresh();
    }

    /**
     * A paid payment we have no row for under that id. The Saudi and Egyptian sites share one Fawaterk account,
     * so this is usually the other site's payment (its student and course ids mean nothing here): ignored.
     * Only one of ours is accepted: started on this site (same site key) and saved before the link was made.
     */
    private function transactionFromGateway(string $gatewayId, array $payLoad, ?array $payment, array $data): ?PaymentTransaction
    {
        $ref = $payLoad['ref'] ?? null;
        if ($ref && ($payLoad['site'] ?? null) === self::siteKey() && is_scalar($ref) && ctype_digit((string) $ref)
            && ($row = PaymentTransaction::find((int) $ref)) && blank($row->invoice_id)
            && (int) $row->student_id === (int) ($payLoad['student_id'] ?? 0)) {
            $row->update(['invoice_id' => $gatewayId]);
            return $row;
        }

        Log::warning("[Fawaterk] Paid payment {$gatewayId} is not one of this site's payments; ignored", ['pay_load' => $payLoad]);
        return null;
    }

    /** Tells this site's payments from the other site's on the shared Fawaterk account (one database per site). */
    public static function siteKey(): string
    {
        $connection = config('database.default');
        return substr(sha1($connection . '|' . config("database.connections.{$connection}.database")), 0, 12);
    }

    private function findByGatewayId(?string $id): ?PaymentTransaction
    {
        return filled($id) ? PaymentTransaction::where('invoice_id', (string) $id)->first() : null;
    }

    private function findFromBody(array $body, array $keys): ?PaymentTransaction
    {
        foreach ($keys as $key) {
            if (filled($body[$key] ?? null) && is_scalar($body[$key]) && ($row = $this->findByGatewayId((string) $body[$key]))) {
                return $row;
            }
        }

        return null;
    }

    private function findForReturn(array $query): ?PaymentTransaction
    {
        $ref = $query['ref'] ?? null;
        if (is_scalar($ref) && ctype_digit((string) $ref) && ($row = PaymentTransaction::find((int) $ref))) {
            return $row;
        }

        foreach (['invoice_id', 'invoiceId', 'transaction_key', 'intent_key'] as $key) {
            if (filled($query[$key] ?? null) && is_scalar($query[$key]) && ($row = $this->findByGatewayId((string) $query[$key]))) {
                return $row;
            }
        }

        return null;
    }

    /** Refund webhooks name Fawaterk's numeric transaction id. */
    private function findRefunded(string $transactionId): ?PaymentTransaction
    {
        if (!ctype_digit($transactionId)) {
            return null;
        }

        return $this->findByGatewayId($transactionId)
            ?? PaymentTransaction::where('raw_response', 'like', '%"gateway_transaction_id":' . $transactionId . ',%')
                ->orWhere('raw_response', 'like', '%"gateway_transaction_id":' . $transactionId . '}%')
                ->latest('id')->first();
    }

    private function gatewayTransactionId(array $data, ?array $payment = null): ?int
    {
        $id = $data['transaction_id'] ?? ($payment['transaction_id'] ?? null);
        return is_numeric($id) ? (int) $id : null;
    }

    private function decodePayLoad($payLoad): array
    {
        if (is_string($payLoad)) {
            $payLoad = json_decode($payLoad, true);
        }

        return is_array($payLoad) ? $payLoad : [];
    }

    private function isPaid(PaymentTransaction $row): bool
    {
        return strtolower(trim((string) $row->status)) === 'paid';
    }

    /** The course page for a single course, otherwise the site's home page. */
    public function frontendUrlFor(?PaymentTransaction $transaction): string
    {
        $base = rtrim((string) env('FRONTEND_URL', 'https://eg.nartaqi.net'), '/');
        $roundId = $transaction ? ($transaction->round_id ?: (((array) $transaction->pay_load)['round_id'] ?? null)) : null;

        return $roundId ? $base . '/course/' . $roundId : $base;
    }
}
