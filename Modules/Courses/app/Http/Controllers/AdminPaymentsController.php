<?php

namespace Modules\Courses\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Authentication\Models\Student;
use Modules\Courses\Models\PaymentConfirmationsModel;
use Modules\Courses\Models\PaymentTransaction;
use Modules\Courses\Models\Rounds;
use Modules\Courses\Models\UserRounds;

/**
 * Admin payments page: every online payment attempt (payment_transactions, one row per "pay" click),
 * grouped per student and course to tell who paid, who started and did not finish, and who kept failing,
 * with the gateway's reason when it gave one. Bank transfers (payment_confirmations) are shown alongside.
 */
class AdminPaymentsController extends Controller
{
    private const JOURNEY_LABELS = [
        'paid' => 'دفع',
        'failed' => 'حاول وفشل الدفع',
        'abandoned' => 'دخل ولم يكمل الدفع',
        'in_progress' => 'جاري الدفع الآن',
        'refunded' => 'تم استرداد المبلغ',
    ];

    /** Numbers for the top of the page. */
    public function summary(Request $request)
    {
        $data = $request->validate($this->dateRules() + ['round_id' => 'nullable|integer']);
        $base = fn () => $this->filtered(PaymentTransaction::query(), $data);

        $byStatus = [];
        foreach (array_keys(PaymentTransaction::STATUS_LABELS) as $group) {
            $byStatus[$group] = $base()->inStatusGroup($group)->count();
        }

        // Per student and course: did they ever pay, and did they have an unpaid try?
        $journeys = $base()
            ->selectRaw('student_id, round_id, '
                . 'SUM(CASE WHEN ' . PaymentTransaction::SQL_PAID . ' THEN 1 ELSE 0 END) AS paid_count, '
                . 'SUM(CASE WHEN ' . PaymentTransaction::SQL_PAID . ' THEN 0 ELSE 1 END) AS unpaid_count')
            ->groupBy('student_id', 'round_id')
            ->get();
        $attemptedStudents = $journeys->pluck('student_id')->unique()->count();
        $paidStudents = $journeys->where('paid_count', '>', 0)->pluck('student_id')->unique()->count();

        $revenue = $base()->whereRaw(PaymentTransaction::SQL_PAID)
            ->selectRaw('currency, SUM(amount) AS amount, COUNT(*) AS payments')
            ->groupBy('currency')->get()
            ->map(fn ($r) => ['currency' => $r->currency, 'amount' => round((float) $r->amount, 2), 'payments' => (int) $r->payments]);

        // Paid for a course but has no subscription to it (needs a look).
        $paidNotEnrolled = $base()->whereRaw(PaymentTransaction::SQL_PAID)->whereNotNull('round_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('student_rounds')
                ->whereColumn('student_rounds.student_id', 'payment_transactions.student_id')
                ->whereColumn('student_rounds.round_id', 'payment_transactions.round_id'))
            ->count();

        // Most common reasons the gateway gave for failed payments (newest 1000 failures).
        $reasons = $base()->inStatusGroup('failed')->latest('id')->limit(1000)->get(['id', 'status', 'raw_response', 'created_at'])
            ->map(fn ($t) => $t->failureReason() ?? 'لم توضح بوابة الدفع السبب')
            ->countBy()->sortDesc()->take(10)
            ->map(fn ($count, $reason) => ['reason' => $reason, 'count' => $count])->values();

        $byRound = $base()->whereNotNull('round_id')
            ->selectRaw('round_id, COUNT(*) AS attempts, '
                . 'SUM(CASE WHEN ' . PaymentTransaction::SQL_PAID . ' THEN 1 ELSE 0 END) AS paid, '
                . 'SUM(CASE WHEN ' . PaymentTransaction::SQL_PAID . ' THEN amount ELSE 0 END) AS revenue')
            ->groupBy('round_id')->orderByDesc('attempts')->limit(15)->get();
        $roundNames = Rounds::whereIn('id', $byRound->pluck('round_id'))->pluck('name', 'id');

        $transfers = PaymentConfirmationsModel::query()
            ->when($data['round_id'] ?? null, fn ($q, $id) => $q->where('round_id', $id))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d . ' 00:00:00'))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', $d . ' 23:59:59'));

        return res_data([
            'online' => [
                'attempts' => array_sum($byStatus),
                'by_status' => $byStatus,
                'students_attempted' => $attemptedStudents,
                'students_paid' => $paidStudents,
                'students_never_paid' => $attemptedStudents - $paidStudents,
                // Paid in the end, after at least one unpaid try for the same course.
                'students_paid_after_retry' => $journeys->filter(fn ($j) => $j->paid_count > 0 && $j->unpaid_count > 0)->pluck('student_id')->unique()->count(),
                'conversion_rate' => $attemptedStudents ? round($paidStudents * 100 / $attemptedStudents, 1) : 0,
                'revenue' => $revenue->values(),
                'paid_not_enrolled' => $paidNotEnrolled,
                'top_failure_reasons' => $reasons,
                'by_round' => $byRound->map(fn ($r) => [
                    'round_id' => (int) $r->round_id,
                    'round_name' => $roundNames[$r->round_id] ?? null,
                    'attempts' => (int) $r->attempts,
                    'paid' => (int) $r->paid,
                    'revenue' => round((float) $r->revenue, 2),
                ])->values(),
            ],
            'bank_transfers' => [
                'pending' => (clone $transfers)->where('status', 'pending')->count(),
                'approved' => (clone $transfers)->where('status', 'approved')->count(),
                'rejected' => (clone $transfers)->where('status', 'rejected')->count(),
                'approved_amount' => round((float) (clone $transfers)->where('status', 'approved')->sum('amount'), 2),
            ],
            'abandon_after_minutes' => PaymentTransaction::ABANDON_AFTER_MINUTES,
        ], 'success', 200);
    }

    /** Every payment attempt, newest first. */
    public function transactions(Request $request)
    {
        $data = $request->validate($this->dateRules() + [
            'status' => 'nullable|in:paid,pending,abandoned,failed,refunded',
            'round_id' => 'nullable|integer',
            'student_id' => 'nullable|integer',
            'type' => 'nullable|in:single,cart',
            'coupon_code' => 'nullable|string|max:100',
            'search' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $page = $this->filtered(PaymentTransaction::query(), $data)
            ->when($data['status'] ?? null, fn ($q, $group) => $q->inStatusGroup($group))
            ->when($data['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($data['coupon_code'] ?? null, fn ($q, $code) => $q->where('pay_load', 'like', '%' . strtoupper($code) . '%'))
            ->latest('id')
            ->paginate($data['per_page'] ?? 20);

        $items = $page->getCollection();
        $context = $this->context($items);
        $page->setCollection($items->map(fn ($t) => $this->transactionRow($t, $context)));

        return res_data($page, 'success', 200);
    }

    /**
     * One row per student and course (cart purchases are their own row): how many times they tried,
     * and how it ended. category: paid / failed / abandoned / in_progress / refunded.
     */
    public function students(Request $request)
    {
        $data = $request->validate($this->dateRules() + [
            'category' => 'nullable|in:paid,failed,abandoned,in_progress,refunded',
            'min_attempts' => 'nullable|integer|min:1',
            'round_id' => 'nullable|integer',
            'student_id' => 'nullable|integer',
            'search' => 'nullable|string|max:100',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $paid = 'SUM(CASE WHEN ' . PaymentTransaction::SQL_PAID . ' THEN 1 ELSE 0 END)';
        $failed = 'SUM(CASE WHEN ' . PaymentTransaction::SQL_FAILED . ' THEN 1 ELSE 0 END)';
        $pending = 'SUM(CASE WHEN ' . PaymentTransaction::SQL_PENDING . ' THEN 1 ELSE 0 END)';
        $refunded = 'SUM(CASE WHEN ' . PaymentTransaction::SQL_REFUNDED . ' THEN 1 ELSE 0 END)';
        $threshold = PaymentTransaction::abandonThreshold();

        $query = $this->filtered(PaymentTransaction::query(), $data)
            ->selectRaw("student_id, round_id, COUNT(*) AS attempts, $paid AS paid_count, $failed AS failed_count, "
                . "$pending AS pending_count, $refunded AS refunded_count, MIN(created_at) AS first_attempt_at, "
                . 'MAX(created_at) AS last_attempt_at, MAX(id) AS last_transaction_id, '
                . 'MAX(CASE WHEN ' . PaymentTransaction::SQL_PAID . ' THEN updated_at END) AS paid_at, '
                . 'SUM(CASE WHEN ' . PaymentTransaction::SQL_PAID . ' THEN amount ELSE 0 END) AS paid_amount')
            ->groupBy('student_id', 'round_id');

        match ($data['category'] ?? null) {
            'paid' => $query->havingRaw("$paid > 0"),
            'refunded' => $query->havingRaw("$paid = 0 AND $refunded > 0"),
            'failed' => $query->havingRaw("$paid = 0 AND $refunded = 0 AND $failed > 0"),
            'abandoned' => $query->havingRaw("$paid = 0 AND $refunded = 0 AND $failed = 0 AND MAX(created_at) < ?", [$threshold]),
            'in_progress' => $query->havingRaw("$paid = 0 AND $refunded = 0 AND $failed = 0 AND MAX(created_at) >= ?", [$threshold]),
            default => null,
        };
        if (!empty($data['min_attempts'])) {
            $query->havingRaw('COUNT(*) >= ?', [(int) $data['min_attempts']]);
        }

        $page = $query->orderByDesc('last_attempt_at')->paginate($data['per_page'] ?? 20);
        $rows = $page->getCollection();

        $students = Student::whereIn('id', $rows->pluck('student_id')->filter()->unique())->get(['id', 'name', 'phone'])->keyBy('id');
        $rounds = Rounds::whereIn('id', $rows->pluck('round_id')->filter()->unique())->pluck('name', 'id');
        $lastTries = PaymentTransaction::whereIn('id', $rows->pluck('last_transaction_id'))->get()->keyBy('id');
        $enrolled = $this->enrollments($rows);
        $transfers = $this->transfersFor($rows);

        $page->setCollection($rows->map(function ($row) use ($students, $rounds, $lastTries, $enrolled, $transfers, $threshold) {
            $category = match (true) {
                $row->paid_count > 0 => 'paid',
                $row->refunded_count > 0 => 'refunded',
                $row->failed_count > 0 => 'failed',
                (string) $row->last_attempt_at < $threshold => 'abandoned',
                default => 'in_progress',
            };
            $student = $students[$row->student_id] ?? null;
            $last = $lastTries[$row->last_transaction_id] ?? null;
            $isEnrolled = $row->round_id ? isset($enrolled[$row->student_id . ':' . $row->round_id]) : null;

            return [
                'student' => $student ? $student->only(['id', 'name', 'phone']) : ['id' => $row->student_id],
                'round' => $row->round_id ? ['id' => (int) $row->round_id, 'name' => $rounds[$row->round_id] ?? null] : null,
                'type' => $row->round_id ? 'single' : 'cart',
                'category' => $category,
                'category_label' => self::JOURNEY_LABELS[$category],
                'attempts' => (int) $row->attempts,
                'paid_count' => (int) $row->paid_count,
                'failed_count' => (int) $row->failed_count,
                'not_finished_count' => (int) $row->pending_count,
                'retried' => $row->attempts > 1,
                'first_attempt_at' => $this->iso($row->first_attempt_at),
                'last_attempt_at' => $this->iso($row->last_attempt_at),
                'paid_at' => $this->iso($row->paid_at),
                'paid_amount' => round((float) $row->paid_amount, 2),
                'currency' => $last?->currency,
                'last_status' => $last?->status,
                'last_failure_reason' => $last?->failureReason(),
                'last_coupon_code' => $last?->couponCode(),
                'enrolled' => $isEnrolled,
                // Paid but not subscribed to the course: needs a look.
                'paid_not_enrolled' => $row->round_id && $row->paid_count > 0 && !$isEnrolled,
                // Bank transfer for the same course (e.g. failed online, then paid by transfer).
                'bank_transfer_status' => $row->round_id ? ($transfers[$row->student_id . ':' . $row->round_id] ?? null) : null,
            ];
        }));

        return res_data($page, 'success', 200);
    }

    /** Everything about one student's payments: online attempts, bank transfers and subscriptions. */
    public function studentDetails(Request $request)
    {
        $data = $request->validate(['student_id' => 'required|integer|exists:students,id']);
        $student = Student::find($data['student_id']);

        $transactions = PaymentTransaction::where('student_id', $student->id)->latest('id')->get();
        $context = $this->context($transactions);
        $transfers = PaymentConfirmationsModel::with('round:id,name')->where('student_id', $student->id)->latest('id')->get();
        $subscriptions = UserRounds::with('round:id,name')->where('student_id', $student->id)->latest('id')->get();

        return res_data([
            'student' => $student->only(['id', 'name', 'phone']),
            'totals' => [
                'attempts' => $transactions->count(),
                'paid' => $transactions->filter(fn ($t) => $t->statusGroup() === 'paid')->count(),
                'failed' => $transactions->filter(fn ($t) => $t->statusGroup() === 'failed')->count(),
                'not_finished' => $transactions->filter(fn ($t) => in_array($t->statusGroup(), ['pending', 'abandoned'], true))->count(),
            ],
            'transactions' => $transactions->map(fn ($t) => $this->transactionRow($t, $context))->values(),
            'bank_transfers' => $transfers->map(fn ($c) => [
                'id' => $c->id,
                'round' => $c->round ? $c->round->only(['id', 'name']) : ['id' => $c->round_id],
                'amount' => $c->amount === null ? null : (float) $c->amount,
                'sender_name' => $c->sender_name,
                'receiver_bank' => $c->receiver_bank,
                'status' => $c->status,
                'image_url' => $c->image_url,
                'created_at' => $c->created_at,
            ])->values(),
            'subscriptions' => $subscriptions->map(fn ($s) => [
                'id' => $s->id,
                'round' => $s->round ? $s->round->only(['id', 'name']) : ['id' => $s->round_id],
                'status' => $s->status,
                'end_date' => $s->end_date,
                'payment_id' => $s->payment_id,
                // How the subscription came: online invoice, or added by admin / free / bank transfer.
                'source' => $s->payment_id ? 'online_payment' : 'admin_or_free_or_transfer',
                'created_at' => $s->created_at,
            ])->values(),
        ], 'success', 200);
    }

    /** One attempt in full: amounts, coupon, the gateway's responses, the reason, and the other tries. */
    public function transactionDetails(Request $request)
    {
        $data = $request->validate(['id' => 'required|integer|exists:payment_transactions,id']);
        $transaction = PaymentTransaction::find($data['id']);
        $context = $this->context(collect([$transaction]));

        $others = PaymentTransaction::where('student_id', $transaction->student_id)
            ->where(fn ($q) => $transaction->round_id ? $q->where('round_id', $transaction->round_id) : $q->whereNull('round_id'))
            ->where('id', '!=', $transaction->id)
            ->latest('id')->get();

        $subscription = $transaction->round_id
            ? UserRounds::where('student_id', $transaction->student_id)->where('round_id', $transaction->round_id)->latest('id')->first()
            : UserRounds::where('payment_id', $transaction->invoice_id)->get();

        return res_data([
            'transaction' => $this->transactionRow($transaction, $context) + [
                'pay_load' => $transaction->pay_load,
                'invoice_url' => $transaction->invoiceUrl(),
            ],
            // The gateway's raw responses, newest first, as saved (invoice_created, payment_callback, webhook_update, payment_failed...).
            'gateway_responses' => $transaction->gatewayEvents(),
            'other_attempts' => $others->map(fn ($t) => [
                'id' => $t->id,
                'invoice_id' => $t->invoice_id,
                'amount' => (float) $t->amount,
                'status' => $t->status,
                'status_group' => $t->statusGroup(),
                'status_label' => PaymentTransaction::STATUS_LABELS[$t->statusGroup()],
                'failure_reason' => $t->failureReason(),
                'created_at' => $t->created_at,
            ])->values(),
            'subscription' => $subscription,
        ], 'success', 200);
    }

    // ------------------------------------------------------------------ helpers

    /** A date from a raw query in the same format as the model dates (ISO 8601, UTC). */
    private function iso($value): ?string
    {
        return blank($value) ? null : Carbon::parse($value, config('app.timezone'))->toJSON();
    }

    private function dateRules(): array
    {
        return ['from' => 'nullable|date', 'to' => 'nullable|date'];
    }

    /** Filters shared by the lists: dates, course, student, search (name, phone or invoice number). */
    private function filtered($query, array $data)
    {
        return $query
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', date('Y-m-d 00:00:00', strtotime($d))))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', date('Y-m-d 23:59:59', strtotime($d))))
            ->when($data['round_id'] ?? null, fn ($q, $id) => $q->where('round_id', $id))
            ->when($data['student_id'] ?? null, fn ($q, $id) => $q->where('student_id', $id))
            ->when($data['search'] ?? null, function ($q, $search) {
                $q->where(function ($w) use ($search) {
                    $w->where('invoice_id', 'like', "%{$search}%")
                        ->orWhereIn('student_id', Student::where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")->select('id'));
                });
            });
    }

    /** Students, courses, attempt numbers and subscriptions for a set of transactions (a few queries, not one per row). */
    private function context(Collection $transactions): array
    {
        // All attempts of these students, to number each try within its student + course.
        $ids = PaymentTransaction::whereIn('student_id', $transactions->pluck('student_id')->filter()->unique())
            ->orderBy('id')
            ->get(['id', 'student_id', 'round_id'])
            ->groupBy(fn ($t) => $t->student_id . ':' . $t->round_id)
            ->map(fn ($group) => $group->pluck('id')->all())
            ->all();

        return [
            'students' => Student::whereIn('id', $transactions->pluck('student_id')->filter()->unique())->get(['id', 'name', 'phone'])->keyBy('id'),
            'rounds' => Rounds::whereIn('id', $transactions->pluck('round_id')->filter()->unique())->pluck('name', 'id'),
            'attempt_ids' => $ids,
            'enrolled' => $this->enrollments($transactions),
            'enrolled_by_invoice' => UserRounds::whereIn('payment_id', $transactions->pluck('invoice_id')->filter())->pluck('payment_id')->flip(),
        ];
    }

    private function transactionRow(PaymentTransaction $t, array $context): array
    {
        $group = $t->statusGroup();
        $student = $context['students'][$t->student_id] ?? null;
        $attemptIds = $context['attempt_ids'][$t->student_id . ':' . $t->round_id] ?? [$t->id];
        $enrolled = $t->round_id
            ? isset($context['enrolled'][$t->student_id . ':' . $t->round_id])
            : isset($context['enrolled_by_invoice'][$t->invoice_id]);

        return [
            'id' => $t->id,
            'invoice_id' => $t->invoice_id,
            'student' => $student ? $student->only(['id', 'name', 'phone']) : ['id' => $t->student_id],
            'round' => $t->round_id ? ['id' => (int) $t->round_id, 'name' => $context['rounds'][$t->round_id] ?? null] : null,
            'type' => $t->type,
            'amount' => (float) $t->amount,
            'currency' => $t->currency,
            'status' => $t->status,
            'status_group' => $group,
            'status_label' => PaymentTransaction::STATUS_LABELS[$group],
            'failure_reason' => $t->failureReason(),
            'gateway' => $t->payment_method,
            'gateway_payment_method' => $t->gatewayPaymentMethod(),
            'coupon_code' => $t->couponCode(),
            // Which try this was for the same course (1 = first), out of how many.
            'attempt_number' => array_search($t->id, $attemptIds, true) + 1,
            'attempts_total' => count($attemptIds),
            'enrolled' => $enrolled,
            'paid_not_enrolled' => $group === 'paid' && !$enrolled,
            'created_at' => $t->created_at,
            'updated_at' => $t->updated_at,
        ];
    }

    /** "student:round" keys that have a subscription. */
    private function enrollments(Collection $rows): array
    {
        $roundIds = $rows->pluck('round_id')->filter()->unique();
        if ($roundIds->isEmpty()) {
            return [];
        }

        return UserRounds::whereIn('student_id', $rows->pluck('student_id')->filter()->unique())
            ->whereIn('round_id', $roundIds)
            ->get(['student_id', 'round_id'])
            ->mapWithKeys(fn ($s) => [$s->student_id . ':' . $s->round_id => true])
            ->all();
    }

    /** Latest bank transfer status per "student:round". */
    private function transfersFor(Collection $rows): array
    {
        $roundIds = $rows->pluck('round_id')->filter()->unique();
        if ($roundIds->isEmpty()) {
            return [];
        }

        return PaymentConfirmationsModel::whereIn('student_id', $rows->pluck('student_id')->filter()->unique())
            ->whereIn('round_id', $roundIds)
            ->orderBy('id')
            ->get(['student_id', 'round_id', 'status'])
            ->mapWithKeys(fn ($c) => [$c->student_id . ':' . $c->round_id => $c->status])
            ->all();
    }
}
