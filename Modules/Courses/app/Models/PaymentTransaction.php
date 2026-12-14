<?php

namespace Modules\Courses\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Authentication\Models\Student;

class PaymentTransaction extends Model
{
    use HasFactory;

    protected $table = 'payment_transactions';

    protected $fillable = [
        'invoice_id',
        'student_id',
        'payment_method',
        'amount',
        'currency',
        'status',
        'type',
        'round_id',
        'pay_load',
        'raw_response',
    ];

    protected $casts = [
        'pay_load' => 'array',
        'raw_response' => 'array',
    ];

    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function round()
    {
        return $this->belongsTo(Rounds::class, 'round_id');
    }

    // ------------------------------------------------------------------ status groups (admin payments page)

    /** A pending attempt older than this is counted as "started but did not finish paying". */
    public const ABANDON_AFTER_MINUTES = 30;

    public const STATUS_LABELS = [
        'paid' => 'تم الدفع',
        'pending' => 'جاري الدفع الآن',
        'abandoned' => 'دخل ولم يكمل الدفع',
        'failed' => 'فشل الدفع',
        'refunded' => 'تم استرداد المبلغ',
    ];

    /** SQL conditions for each group (MySQL and SQLite). Any other gateway status (failed, expired, canceled...) is "failed". */
    public const SQL_PAID = "LOWER(COALESCE(status, '')) = 'paid'";
    public const SQL_PENDING = "LOWER(COALESCE(status, '')) IN ('pending', '')";
    public const SQL_REFUNDED = "LOWER(COALESCE(status, '')) IN ('refunded', 'refund')";
    public const SQL_FAILED = "LOWER(COALESCE(status, '')) NOT IN ('paid', 'pending', '', 'refunded', 'refund')";

    public static function abandonThreshold(): string
    {
        return now()->subMinutes(self::ABANDON_AFTER_MINUTES)->format('Y-m-d H:i:s');
    }

    /** paid / pending / abandoned / failed / refunded */
    public function statusGroup(): string
    {
        $status = strtolower(trim((string) $this->status));

        if ($status === 'paid') {
            return 'paid';
        }
        if (in_array($status, ['refunded', 'refund'], true)) {
            return 'refunded';
        }
        if ($status === 'pending' || $status === '') {
            return $this->created_at && $this->created_at->format('Y-m-d H:i:s') < self::abandonThreshold() ? 'abandoned' : 'pending';
        }

        return 'failed';
    }

    public function scopeInStatusGroup($query, string $group)
    {
        return match ($group) {
            'paid' => $query->whereRaw(self::SQL_PAID),
            'refunded' => $query->whereRaw(self::SQL_REFUNDED),
            'failed' => $query->whereRaw(self::SQL_FAILED),
            'pending' => $query->whereRaw(self::SQL_PENDING)->where('created_at', '>=', self::abandonThreshold()),
            'abandoned' => $query->whereRaw(self::SQL_PENDING)->where(fn ($q) => $q->where('created_at', '<', self::abandonThreshold())->orWhereNull('created_at')),
            default => $query,
        };
    }

    // ------------------------------------------------------------------ what the gateway said

    /** Gateway events saved on the row, newest first (each payment step merges its response into raw_response). */
    public function gatewayEvents(): array
    {
        $raw = is_array($this->raw_response) ? $this->raw_response : [];
        $order = ['refund_webhook', 'cancel_webhook', 'failed_webhook', 'failed_redirect', 'payment_failed', 'webhook_update',
            'payment_callback', 'verification', 'webhook_creation', 'create_error', 'fulfilled'];
        // Our own bookkeeping, not a gateway response.
        $meta = ['api_version', 'gateway_transaction_id', 'merged_duplicate', 'merged_duplicates'];
        $events = [];

        foreach ($order as $key) {
            if (isset($raw[$key]) && is_array($raw[$key])) {
                $events[$key] = $raw[$key];
            }
        }
        // What was left is the response of creating the invoice.
        $created = array_diff_key($raw, array_flip($order), array_flip($meta));
        if ($created) {
            $events['invoice_created'] = $created;
        }

        return $events;
    }

    /**
     * Why the payment did not go through, when the gateway said so (null otherwise).
     * Looks in the newest gateway response first for the fields gateways use for a decline reason.
     */
    public function failureReason(): ?string
    {
        if ($this->statusGroup() === 'paid') {
            return null;
        }

        $reasonKeys = ['errormessage', 'error_message', 'failure_reason', 'failurereason', 'decline_reason', 'declinereason',
            'gateway_message', 'response_message', 'responsemessage', 'status_description', 'statusdescription', 'reason', 'error'];

        foreach ($this->gatewayEvents() as $event) {
            if ($found = self::findString($event, $reasonKeys)) {
                return $found;
            }
        }

        // No explicit reason: the gateway's own status text for a failed/expired/canceled invoice is still useful.
        if ($this->statusGroup() === 'failed') {
            foreach ($this->gatewayEvents() as $event) {
                if ($found = self::findString($event, ['status_text', 'invoice_status', 'status'], ['success', 'pending', 'paid'])) {
                    return $found;
                }
            }
        }

        return null;
    }

    /** The way the student tried to pay at the gateway (Visa-Mastercard, wallet, Fawry...), when known. */
    public function gatewayPaymentMethod(): ?string
    {
        foreach ($this->gatewayEvents() as $event) {
            if ($found = self::findString($event, ['payment_method', 'paymentmethod', 'payment_method_name'])) {
                return $found;
            }
        }

        return null;
    }

    /** The checkout link the gateway gave for this attempt. */
    public function invoiceUrl(): ?string
    {
        $raw = is_array($this->raw_response) ? $this->raw_response : [];
        return $raw['data']['url'] ?? null;
    }

    public function couponCode(): ?string
    {
        $code = is_array($this->pay_load) ? ($this->pay_load['coupon_code'] ?? null) : null;
        return filled($code) ? strtoupper((string) $code) : null;
    }

    /** First non-empty text under one of $keys (any depth, keys compared without case). */
    private static function findString(array $data, array $keys, array $ignoreValues = []): ?string
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), $keys, true) && is_scalar($value)) {
                $text = trim((string) $value);
                if ($text !== '' && !in_array(strtolower($text), $ignoreValues, true) && !is_numeric($text)) {
                    return $text;
                }
            }
        }
        foreach ($data as $value) {
            if (is_array($value) && ($found = self::findString($value, $keys, $ignoreValues))) {
                return $found;
            }
        }

        return null;
    }
}
