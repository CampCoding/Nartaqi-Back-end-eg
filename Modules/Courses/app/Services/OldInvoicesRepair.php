<?php

namespace Modules\Courses\Services;

use Illuminate\Support\Facades\DB;
use Modules\Courses\Models\PaymentTransaction;
use Modules\Courses\Models\UserRounds;
use Throwable;

/**
 * Repairs payment rows saved by the old v2 code.
 *
 * Fawaterk v2 answered createInvoiceLink with "invoiceId" but the old code read "invoice_id", so each attempt
 * was saved without its invoice (amount right, shown "started but did not pay"). When the payment went through,
 * the webhook found no row for the invoice and made a second one: paid, amount 0. This puts the invoice back on
 * the attempt and folds the webhook's row into it (the folded row is kept inside raw_response.merged_duplicate).
 *
 * Paid rows made by the webhook with no attempt behind them are only listed: the Saudi and Egyptian sites share
 * one Fawaterk account and its webhook pointed at one site, so these are mostly the other site's payments.
 */
class OldInvoicesRepair
{
    private const REPORT_LIMIT = 300;

    public function __construct(private FawaterkClient $client)
    {
    }

    /**
     * @param bool          $apply        false = only report
     * @param bool          $checkGateway also ask Fawaterk (v2, until 31 Dec 2026) about attempts still shown unpaid
     * @param callable|null $progress     fn (string $step, int $done, int $total)
     */
    public function run(bool $apply, bool $checkGateway = false, ?callable $progress = null): array
    {
        $report = [
            'invoice_restored' => 0,
            'duplicates_merged' => 0,
            'merged' => [],
            'conflicts' => [],
            'webhook_rows_without_attempt' => ['count' => 0, 'rows' => []],
        ];
        $merging = []; // ids of webhook rows folded (or to be folded) into an attempt

        // 1. Attempts saved without their invoice: the invoice is in their own creation response.
        $candidates = PaymentTransaction::whereNull('invoice_id')->where('raw_response', 'like', '%invoiceId%');
        $total = (clone $candidates)->count();
        $done = 0;

        $candidates->orderBy('id')->chunkById(200, function ($rows) use ($apply, &$report, &$merging, &$done, $total, $progress) {
            foreach ($rows as $row) {
                $done++;
                $invoiceId = self::invoiceIdOf($row);
                if ($invoiceId === null) {
                    continue;
                }

                $duplicate = PaymentTransaction::where('invoice_id', $invoiceId)->where('id', '!=', $row->id)->first();
                if (!$duplicate) {
                    $report['invoice_restored']++;
                    if ($apply) {
                        $row->update(['invoice_id' => $invoiceId]);
                    }
                    continue;
                }

                if ($duplicate->student_id && $row->student_id && (int) $duplicate->student_id !== (int) $row->student_id) {
                    $report['conflicts'][] = ['attempt_id' => $row->id, 'other_row_id' => $duplicate->id, 'invoice_id' => $invoiceId, 'why' => 'different students'];
                    continue;
                }

                $merging[$duplicate->id] = true;
                $report['duplicates_merged']++;
                if (count($report['merged']) < self::REPORT_LIMIT) {
                    $report['merged'][] = [
                        'kept_id' => $row->id, 'removed_id' => $duplicate->id, 'invoice_id' => $invoiceId,
                        'student_id' => $row->student_id, 'amount' => (float) $row->amount,
                        'status' => self::mergedStatus($row->status, $duplicate->status),
                    ];
                }
                if ($apply) {
                    $this->merge($row, $duplicate, $invoiceId);
                }
            }
            $progress && $progress('attempts', $done, $total);
        });

        // 2. Rows the old webhook made with no attempt of this site behind them.
        PaymentTransaction::where('raw_response', 'like', '%"webhook_creation"%')->orderBy('id')
            ->chunkById(200, function ($rows) use (&$report, $merging) {
                $enrolled = UserRounds::whereIn('payment_id', $rows->pluck('invoice_id')->filter()->all())
                    ->get(['student_id', 'round_id', 'payment_id'])
                    ->groupBy('payment_id');

                foreach ($rows as $row) {
                    if (isset($merging[$row->id])) {
                        continue;
                    }
                    $report['webhook_rows_without_attempt']['count']++;
                    if (count($report['webhook_rows_without_attempt']['rows']) < self::REPORT_LIMIT) {
                        $report['webhook_rows_without_attempt']['rows'][] = [
                            'id' => $row->id, 'invoice_id' => $row->invoice_id, 'student_id' => $row->student_id,
                            'round_id' => $row->round_id, 'type' => $row->type, 'currency' => $row->currency,
                            'status' => $row->status, 'created_at' => (string) $row->created_at,
                            'enrolled_here_by_it' => ($enrolled[$row->invoice_id] ?? collect())
                                ->map(fn ($e) => ['student_id' => $e->student_id, 'round_id' => $e->round_id])->values()->all(),
                        ];
                    }
                }
            });

        if ($checkGateway) {
            $report['gateway_check'] = $this->checkGateway($apply, $merging, $progress);
        }

        return $report;
    }

    /** Attempts still shown unpaid: what Fawaterk says about them now. Paid ones are marked paid (nobody is enrolled here). */
    private function checkGateway(bool $apply, array $merging, ?callable $progress): array
    {
        $result = ['checked' => 0, 'paid' => 0, 'ended_unpaid' => 0, 'still_pending' => 0, 'errors' => 0,
            'paid_rows' => [], 'error_samples' => []];

        $unpaid = PaymentTransaction::whereRaw(PaymentTransaction::SQL_PENDING);
        $total = (clone $unpaid)->count();
        $done = 0;

        $unpaid->orderBy('id')->chunkById(100, function ($rows) use ($apply, $merging, &$result, &$done, $total, $progress) {
            foreach ($rows as $row) {
                $done++;
                $raw = (array) $row->raw_response;
                if (($raw['api_version'] ?? 'v2') === 'v3') {
                    continue; // checked by the current code on every webhook / return
                }
                $invoiceId = $row->invoice_id ?: self::invoiceIdOf($row);
                if (!$invoiceId || !ctype_digit((string) $invoiceId) || isset($merging[$row->id])) {
                    continue;
                }
                // Another row holds this invoice: a merge still to do (dry run) or a conflict left for a person.
                if (PaymentTransaction::where('invoice_id', $invoiceId)->where('id', '!=', $row->id)->exists()) {
                    continue;
                }

                $result['checked']++;
                try {
                    $payment = $this->client->getPayment((string) $invoiceId, 'v2');
                } catch (Throwable $e) {
                    $result['errors']++;
                    if (count($result['error_samples']) < 5) {
                        $result['error_samples'][] = ['id' => $row->id, 'invoice_id' => $invoiceId, 'error' => mb_substr($e->getMessage(), 0, 200)];
                    }
                    continue;
                }

                if ($payment['paid']) {
                    $result['paid']++;
                    $enrolled = $row->round_id
                        ? UserRounds::where('student_id', $row->student_id)->where('round_id', $row->round_id)->exists()
                        : null;
                    if (count($result['paid_rows']) < self::REPORT_LIMIT) {
                        $result['paid_rows'][] = ['id' => $row->id, 'invoice_id' => $invoiceId, 'student_id' => $row->student_id,
                            'round_id' => $row->round_id, 'type' => $row->type, 'amount' => (float) $row->amount,
                            'student_has_this_course' => $enrolled];
                    }
                    if ($apply) {
                        $row->update(['invoice_id' => $invoiceId, 'status' => 'paid', 'raw_response' => $raw + ['verification' => $payment['raw']]]);
                    }
                } elseif (in_array($payment['status'], ['expired', 'failed', 'canceled', 'cancelled'], true)) {
                    $result['ended_unpaid']++;
                    if ($apply) {
                        $row->update(['invoice_id' => $invoiceId, 'status' => $payment['status'] === 'cancelled' ? 'canceled' : $payment['status'],
                            'raw_response' => $raw + ['verification' => $payment['raw']]]);
                    }
                } else {
                    $result['still_pending']++;
                }
            }
            $progress && $progress('gateway', $done, $total);
        });

        return $result;
    }

    private function merge(PaymentTransaction $attempt, PaymentTransaction $duplicate, string $invoiceId): void
    {
        DB::transaction(function () use ($attempt, $duplicate, $invoiceId) {
            $raw = (array) $attempt->raw_response;
            foreach ((array) $duplicate->raw_response as $key => $value) {
                if (!array_key_exists($key, $raw)) {
                    $raw[$key] = $value; // webhook_creation, webhook_update, payment_callback...
                }
            }
            $raw['merged_duplicate'] = $duplicate->attributesToArray();

            $status = self::mergedStatus($attempt->status, $duplicate->status);
            $duplicate->delete(); // first: invoice_id is unique
            $attempt->update(['invoice_id' => $invoiceId, 'status' => $status, 'raw_response' => $raw]);
        });
    }

    /** paid wins, then refunded, then what the webhook said last. */
    private static function mergedStatus(?string $attempt, ?string $webhook): string
    {
        $statuses = array_map(fn ($s) => strtolower(trim((string) $s)), [$attempt, $webhook]);
        foreach (['paid', 'refunded'] as $wins) {
            if (in_array($wins, $statuses, true)) {
                return $wins;
            }
        }

        return $statuses[1] !== '' ? $statuses[1] : ($statuses[0] !== '' ? $statuses[0] : 'pending');
    }

    private static function invoiceIdOf(PaymentTransaction $row): ?string
    {
        $raw = (array) $row->raw_response;
        $id = $raw['data']['invoiceId'] ?? null;

        return is_scalar($id) && ctype_digit((string) $id) ? (string) $id : null;
    }
}
